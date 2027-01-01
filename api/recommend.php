<?php

/**
 * Matching earphones to a preference target.
 *
 * Ported from the scoring half of backend/ai_service.py. Constants,
 * rounding and sort order are all carried across unchanged — this is the
 * function that decides what somebody is told to buy, so "close enough"
 * is not a standard it can be held to.
 *
 * The pipeline:
 *
 *   1. drop anything not fully measured
 *   2. re-express every earphone relative to the reference device
 *   3. score each one by distance from the target
 *   4. keep the closest fifteen, re-sort by price, show five
 */

require_once __DIR__ . "/numeric.php";

const REC_BANDS = ["bass_gain", "treble_gain", "presence_gain"];

/**
 * The reference device, and why the baseline is a device at all.
 *
 * These three figures are the CrinEar Reference (sample 2) measured on the
 * same rig as every earphone in the catalogue -- both come from
 * squig.link/data/, so one apparatus and one calibration sit behind the
 * whole comparison. They are the mean of its left and right channels,
 * computed by backend/measurement_parser.py over the same bands the
 * catalogue uses: bass 20-250 Hz, presence 2-6 kHz, treble 6-16 kHz, each
 * relative to a 500-2000 Hz midrange reference.
 *
 * The baseline used to be the catalogue's own median, which is a defensible
 * statistic but a circular one: "typical" was defined by whichever
 * earphones happened to have been imported, so adding fifty bassy models
 * would silently move every score. A named device does not move. It also
 * gives the zero point a meaning someone can check -- "flat" is no longer
 * an average of a list, it is one earphone anybody can measure.
 *
 * Two consequences, both intended:
 *
 *   - The reference is itself in the catalogue, so a listener whose profile
 *     is 0/0/0 scores it 100. That is the origin doing its job, not a bug.
 *   - It sits 1.70 dB under the old median in bass and 1.56 dB under in
 *     treble, so every centred value rises by that much and recommendations
 *     run leaner than they did. The rankings are not comparable with any
 *     screenshot taken before this change.
 */
const REC_REFERENCE_BASELINE = [
    "bass_gain" => 3.16,
    "presence_gain" => 5.13,
    "treble_gain" => -2.28,
];

// Each dB of error costs five points of match. Twenty dB out scores zero.
const REC_SCORE_SCALE = 5;

const REC_MEASUREMENT_DECIMALS = 2;

const REC_CANDIDATE_POOL_SIZE = 15;
const REC_RESULTS_SHOWN = 5;


/**
 * The middle value, not the mean.
 *
 * No longer on the live path: REC_REFERENCE_BASELINE replaced the median as
 * the baseline. Both this and rec_catalog_baseline() are kept because the
 * golden vectors in tests/compare_with_python.php were generated from the
 * Python and still check them, so deleting them would delete the evidence
 * that the port was faithful rather than the code that was wrong.
 *
 * One strangely measured earphone drags an average around; it barely moves
 * a median. When the baseline was "what is typical", robustness against
 * outliers was the requirement.
 */
function rec_median($values) {
    if (!$values) {
        return 0.0;
    }
    $ordered = $values;
    sort($ordered, SORT_NUMERIC);
    $count = count($ordered);
    $mid = intdiv($count, 2);

    if ($count % 2) {
        return $ordered[$mid];
    }
    return ($ordered[$mid - 1] + $ordered[$mid]) / 2;
}


function rec_catalog_baseline($iems, $bands = REC_BANDS) {
    $baseline = [];
    foreach ($bands as $band) {
        $values = [];
        foreach ($iems as $iem) {
            $values[] = (float)$iem[$band];
        }
        $baseline[$band] = rec_median($values);
    }
    return $baseline;
}


/**
 * An earphone missing any band is dropped rather than scored on what it
 * has. Otherwise a partial measurement could win by having less to be
 * wrong about.
 */
function rec_has_complete_measurement($iem) {
    foreach (REC_BANDS as $band) {
        if (($iem[$band] ?? null) === null) {
            return false;
        }
    }
    return true;
}


/**
 * Re-express an earphone relative to the reference device.
 *
 * Measurements are taken at different volumes, so raw numbers are not
 * comparable between earphones. Subtracting the reference turns "this much
 * bass" into "this much more bass than the reference device", which is the
 * only form in which comparing them to a listener's target means anything.
 */
function rec_centre_on_reference($iem, $baseline) {
    $centred = [];
    foreach (REC_BANDS as $band) {
        $centred[$band] = py_round(
            (float)$iem[$band] - $baseline[$band],
            REC_MEASUREMENT_DECIMALS
        );
    }
    return $centred;
}


function rec_agreement_score($preferenceDb, $iemDb) {
    return max(0, py_round(100 - abs($preferenceDb - $iemDb) * REC_SCORE_SCALE, 1));
}


function rec_score_iem($iem, $profile, $baseline) {
    $centred = rec_centre_on_reference($iem, $baseline);

    // Manhattan distance: the errors add up rather than being averaged, so
    // being badly wrong in one band is not forgiven by being right in the
    // other two.
    $distance = 0.0;
    $bandMatch = [];
    foreach (REC_BANDS as $band) {
        $preference = (float)$profile[$band];
        $distance += abs($preference - $centred[$band]);
        $bandMatch[$band] = rec_agreement_score($preference, $centred[$band]);
    }

    return [
        "iem_id" => $iem["id"],
        "name" => $iem["name"],
        "brand" => $iem["brand"],
        "sound_signature" => $iem["sound_signature"],
        "price" => $iem["price"] !== null ? (float)$iem["price"] : null,
        "image_url" => $iem["image_url"] ?? null,
        "retailer_name" => $iem["retailer_name"],
        "product_url" => $iem["product_url"] ?: ($iem["shop_link"] ?? null),
        "gains" => $centred,
        "band_match" => $bandMatch,
        "match_score" => max(0, py_round(100 - $distance * REC_SCORE_SCALE, 1)),
    ];
}


/**
 * Cheapest first, with unpriced entries last.
 *
 * Mirrors Python's (price is None, price or 0) tuple: the boolean sorts
 * before the number, so everything with a price comes first.
 */
function rec_price_sort_key($recommendation) {
    $price = $recommendation["price"];
    return [$price === null ? 1 : 0, $price === null ? 0 : $price];
}


/**
 * Two stages, and the second is the point.
 *
 * Ranking on match alone would happily put the most expensive model in the
 * catalogue at the top for scoring two percent better than something a
 * fraction of the price. Narrowing to the closest fifteen first and then
 * sorting those by price gives something that suits the listener AND that
 * they might actually buy.
 */
function rec_rank_recommendations($scored) {
    // usort has been stable since PHP 8.0, which matters: Python's sorted()
    // is stable too, so earphones with identical scores keep their original
    // relative order in both. Without that guarantee the two versions could
    // return different sets from the same data.
    $byMatch = $scored;
    usort($byMatch, function ($a, $b) {
        return $b["match_score"] <=> $a["match_score"];
    });

    $candidates = array_slice($byMatch, 0, REC_CANDIDATE_POOL_SIZE);

    usort($candidates, function ($a, $b) {
        return rec_price_sort_key($a) <=> rec_price_sort_key($b);
    });

    return array_slice($candidates, 0, REC_RESULTS_SHOWN);
}


/**
 * The whole pipeline, from a raw catalogue and a target.
 */
function rec_recommend($catalogue, $profile) {
    $scorable = [];
    foreach ($catalogue as $iem) {
        if (rec_has_complete_measurement($iem)) {
            $scorable[] = $iem;
        }
    }

    // Fixed, not derived from $scorable. Importing or removing earphones now
    // changes which ones are recommended but never what "flat" means, which
    // was the point of moving off the median.
    $baseline = REC_REFERENCE_BASELINE;

    $scored = [];
    foreach ($scorable as $iem) {
        $scored[] = rec_score_iem($iem, $profile, $baseline);
    }

    return [
        "baseline" => $baseline,
        "scored" => $scored,
        "recommendations" => rec_rank_recommendations($scored),
    ];
}
