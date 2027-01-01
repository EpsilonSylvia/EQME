<?php

/**
 * The results page, in one response.
 *
 * Replaces /recommendations/<user_id> on the Flask service — note that the
 * user id is gone from the address entirely. It comes from the session now,
 * so there is nothing in the request for anyone to change.
 *
 * The layer separation is kept exactly as it was in Python:
 *
 *   assessments -> aggregation -> the target
 *                                   |
 *                                   +-> analysis    (interpretation)
 *                                   +-> ranking     (application)
 *                                   +-> hearing     (read-only consumer)
 */

require_once __DIR__ . "/session.php";
require_once __DIR__ . "/db.php";
require_once __DIR__ . "/preference_profile.php";
require_once __DIR__ . "/hearing_preservation.php";
require_once __DIR__ . "/recommend.php";
require_once __DIR__ . "/graph_interpretation.php";
require_once __DIR__ . "/errors.php";
start_secure_session();
header("Content-Type: application/json");

if (!isset($_SESSION["user_id"])) {
    http_response_code(401);
    echo json_encode(["error" => "Not logged in"]);
    exit;
}

$userId = (int)$_SESSION["user_id"];

try {
    $pdo = get_pdo();

    // Shared with api/profile.php, so the two pages cannot end up loading
    // different inputs and reporting different profiles.
    $assessments = pp_fetch_assessments($pdo, $userId);

    if (!$assessments) {
        http_response_code(404);
        echo json_encode(["error" => "No auditory profile found for this user"]);
        exit;
    }

    $catalogue = $pdo->query(
        "SELECT i.id, i.name, i.brand, i.sound_signature, i.bass_gain,
                i.treble_gain, i.presence_gain, i.price, i.image_url,
                i.shop_link,
                r.name AS retailer_name, r.product_url
         FROM iems i
         LEFT JOIN retailers r ON i.retailer_id = r.retailer_id"
    )->fetchAll();

    // Which assessments to build the target from.
    //
    // "overall" is the default and the honest answer: every sitting folds
    // into one target, weighted by confidence and recency. It replaced
    // "most recent row wins", which discarded every assessment but the
    // last.
    //
    // "latest" exists because a listener who has just finished a test
    // reasonably wants to know what THAT test said, separately from the
    // average of everything. It is the same code path with one row
    // instead of all of them, so the two cannot drift apart.
    // "assessment" is the third: one named sitting from the history,
    // which is what opening a past test from the Report page asks for. It
    // is the same single-row path as "latest", pointed at a row the
    // listener chose rather than the newest one.
    $requested = isset($_GET["assessment"]) ? (int)$_GET["assessment"] : 0;

    $scope = ($_GET["scope"] ?? "overall") === "latest" ? "latest" : "overall";
    // pp_fetch_assessments() orders newest first, so the most recent
    // sitting is simply the first row.
    $scoped = $scope === "latest" ? [$assessments[0]] : $assessments;
    $viewing = null;

    if ($requested > 0) {
        // Matched against the rows already fetched for this session's
        // user, so an id belonging to somebody else simply is not in the
        // list. There is no separate lookup that could be talked into
        // reading another person's assessment.
        foreach ($assessments as $row) {
            if ((int)$row["id"] === $requested) {
                $viewing = $row;
                break;
            }
        }

        if ($viewing === null) {
            http_response_code(404);
            echo json_encode(["error" => "That test is not one of yours."]);
            exit;
        }

        $scope = "assessment";
        $scoped = [$viewing];
    }

    $aggregated = pp_build($scoped);
    $target = $aggregated["target"];

    $result = rec_recommend($catalogue, $target);

    // Explanation, added after the ranking is finished. Same rule as
    // hearing_preservation below: a layer whose job is to describe the
    // result must not be in a position to change it, so it runs on the
    // five that were already chosen.
    $recommendations = gi_annotate($result["recommendations"], $target);

    echo json_encode([
        "user_id" => $userId,

        // Echoed back so the page can show which scope produced what is
        // on screen, rather than assuming its own toggle is in step with
        // the response it is rendering.
        "scope" => $scope,
        "totalAssessments" => count($assessments),

        // Null unless one named sitting was asked for. The page shows the
        // date in its heading, and takes it from here rather than from the
        // address bar, so what is named is what was actually loaded.
        "assessmentId" => $viewing ? (int)$viewing["id"] : null,
        "takenAt" => $viewing ? $viewing["created_at"] : null,
        "assessmentConfidence" => $viewing && $viewing["confidence_score"] !== null
            ? (float)$viewing["confidence_score"]
            : null,

        // Kept under this key because the curve drawing and the IEM cards
        // already read it. It is the aggregate now rather than the last
        // row, which is the only thing that changed for them.
        "profile" => [
            "bass_gain" => (float)$target["bass_gain"],
            "treble_gain" => (float)$target["treble_gain"],
            "presence_gain" => (float)$target["presence_gain"],
        ],
        "preference" => [
            "target" => $target,
            "spread" => $aggregated["spread"],
            "regions" => $aggregated["regions"],
            "analysis" => $aggregated["analysis"],
            "assessment_count" => $aggregated["assessment_count"],
            "dominant_share" => $aggregated["dominant_share"],
        ],
        "recommendations" => $recommendations,
        // Assembled after the ranking, so it cannot influence it even by
        // accident. Reads the target; changes nothing.
        "hearing_preservation" => hp_build($aggregated),
    ]);
} catch (PDOException $e) {
    fail_json(500, "Something went wrong loading recommendations.", $e, "recommendations.php");
}
