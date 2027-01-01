<?php

/**
 * The IEM catalogue, for administrators.
 *
 * GET  ?q=moondrop&page=0   — search by brand or model, paged
 * PUT  {id, brand, name, price, shopLink, retailerId}
 *
 * The paper describes the Admin as responsible for "managing the IEM
 * profiles and maintaining the IEM database". Until now that meant
 * phpMyAdmin.
 *
 * WHAT IS DELIBERATELY NOT EDITABLE
 * bass_gain, treble_gain, presence_gain, fr_curve_json and
 * sound_signature. Those are measurements, imported from published
 * frequency-response data and derived from it by the calibration in
 * backend/. They are the evidence the recommendations rest on, and a
 * field that lets someone type a different number by hand turns a
 * measurement into an opinion — silently, and in a way no later reader
 * could detect. Re-importing is the way to change them.
 *
 * Editable: the commercial facts that go stale and have nothing to do
 * with the acoustics — the name as it should be displayed, the price,
 * where to buy it.
 */

require_once __DIR__ . "/../session.php";
require_once __DIR__ . "/../db.php";
require_once __DIR__ . "/../csrf.php";
require_once __DIR__ . "/../roles.php";
require_once __DIR__ . "/../errors.php";
start_secure_session();
header("Content-Type: application/json");

require_admin();

const IEM_PAGE_SIZE = 25;
const IEM_TEXT_MAX = 120;
const IEM_URL_MAX = 500;

$method = $_SERVER["REQUEST_METHOD"] ?? "GET";

if ($method === "GET") {
    iems_list();
    exit;
}
if ($method === "PUT") {
    iems_update();
    exit;
}

http_response_code(405);
echo json_encode(["error" => "Use GET or PUT"]);
exit;


function iems_list() {
    $query = trim((string)($_GET["q"] ?? ""));
    $page = max(0, (int)($_GET["page"] ?? 0));

    try {
        $pdo = get_pdo();

        // LIKE with the wildcards in the bound value, not in the SQL.
        // Concatenating them into the statement would put caller text
        // into the query, which is the whole thing prepared statements
        // exist to prevent.
        $where = "";
        $params = [];
        if ($query !== "") {
            $where = "WHERE i.brand LIKE ? OR i.name LIKE ?
                      OR CONCAT(i.brand, ' ', i.name) LIKE ?";
            $like = "%" . $query . "%";
            $params = [$like, $like, $like];
        }

        $countStmt = $pdo->prepare("SELECT COUNT(*) FROM iems i {$where}");
        $countStmt->execute($params);
        $total = (int)$countStmt->fetchColumn();

        // LIMIT and OFFSET are integers cast in PHP rather than bound,
        // because MySQL will not accept a placeholder there in every
        // configuration. Both come from (int) casts, so neither can carry
        // anything but a number.
        $offset = $page * IEM_PAGE_SIZE;
        $stmt = $pdo->prepare(
            "SELECT i.id, i.brand, i.name, i.sound_signature, i.price,
                    i.bass_gain, i.treble_gain, i.presence_gain,
                    i.image_url, i.shop_link, i.retailer_id,
                    r.name AS retailer_name
             FROM iems i
             LEFT JOIN retailers r ON r.retailer_id = i.retailer_id
             {$where}
             ORDER BY i.brand, i.name
             LIMIT " . IEM_PAGE_SIZE . " OFFSET " . (int)$offset
        );
        $stmt->execute($params);

        $iems = [];
        foreach ($stmt->fetchAll() as $row) {
            $iems[] = [
                "id" => (int)$row["id"],
                "brand" => $row["brand"],
                "name" => $row["name"],
                // Read-only in the interface. Sent so the admin can see
                // what the measurements say while editing the price.
                "soundSignature" => $row["sound_signature"],
                "bass" => iems_gain($row["bass_gain"]),
                "treble" => iems_gain($row["treble_gain"]),
                "presence" => iems_gain($row["presence_gain"]),
                "measured" => $row["bass_gain"] !== null
                    && $row["treble_gain"] !== null
                    && $row["presence_gain"] !== null,
                "price" => $row["price"] !== null ? (float)$row["price"] : null,
                "imageUrl" => $row["image_url"],
                "shopLink" => $row["shop_link"],
                "retailerId" => $row["retailer_id"] !== null ? (int)$row["retailer_id"] : null,
                "retailerName" => $row["retailer_name"],
            ];
        }

        echo json_encode([
            "iems" => $iems,
            "total" => $total,
            "page" => $page,
            "pageSize" => IEM_PAGE_SIZE,
            "pages" => (int)ceil($total / IEM_PAGE_SIZE),
            "retailers" => iems_retailers($pdo),
        ]);
    } catch (PDOException $e) {
        fail_json(500, "Could not load the catalogue.", $e, "admin/iems.php");
    }
}


function iems_gain($value) {
    return $value === null ? null : round((float)$value, 2);
}


function iems_retailers($pdo) {
    $out = [];
    foreach ($pdo->query("SELECT retailer_id, name FROM retailers ORDER BY name") as $row) {
        $out[] = ["id" => (int)$row["retailer_id"], "name" => $row["name"]];
    }
    return $out;
}


function iems_update() {
    $body = json_decode(file_get_contents("php://input"), true);
    csrf_verify_or_fail($_SERVER["HTTP_X_CSRF_TOKEN"] ?? null);

    $id = (int)($body["id"] ?? 0);
    if ($id <= 0) {
        http_response_code(400);
        echo json_encode(["error" => "Which IEM? An id is required."]);
        return;
    }

    $brand = iems_clean($body["brand"] ?? "", IEM_TEXT_MAX);
    $name = iems_clean($body["name"] ?? "", IEM_TEXT_MAX);

    if ($brand === "" || $name === "") {
        http_response_code(400);
        echo json_encode(["error" => "Brand and model are both required."]);
        return;
    }

    // Null rather than zero for "unknown". The recommendation ranking
    // sorts unpriced entries last on purpose, and a zero would sort them
    // first as the cheapest thing in the catalogue.
    $price = null;
    if (isset($body["price"]) && $body["price"] !== "" && $body["price"] !== null) {
        if (!is_numeric($body["price"]) || (float)$body["price"] < 0) {
            http_response_code(400);
            echo json_encode(["error" => "Price must be a number, or blank if unknown."]);
            return;
        }
        $price = round((float)$body["price"], 2);
    }

    $shopLink = trim((string)($body["shopLink"] ?? ""));
    if ($shopLink !== "" && !iems_link_is_safe($shopLink)) {
        http_response_code(400);
        echo json_encode([
            "error" => "The shop link must be an http or https address.",
        ]);
        return;
    }
    $shopLink = $shopLink === "" ? null : mb_substr($shopLink, 0, IEM_URL_MAX);

    $retailerId = isset($body["retailerId"]) && $body["retailerId"] !== ""
        ? (int)$body["retailerId"] : null;

    try {
        $pdo = get_pdo();

        if ($retailerId !== null && !iems_retailer_exists($pdo, $retailerId)) {
            http_response_code(400);
            echo json_encode(["error" => "No retailer with that id."]);
            return;
        }

        $stmt = $pdo->prepare(
            "UPDATE iems
                SET brand = ?, name = ?, price = ?, shop_link = ?, retailer_id = ?
              WHERE id = ?"
        );
        $stmt->execute([$brand, $name, $price, $shopLink, $retailerId, $id]);

        if ($stmt->rowCount() === 0 && !iems_exists($pdo, $id)) {
            http_response_code(404);
            echo json_encode(["error" => "No IEM with that id."]);
            return;
        }

        echo json_encode([
            "status" => "ok",
            "id" => $id,
            "brand" => $brand,
            "name" => $name,
            "price" => $price,
            "shopLink" => $shopLink,
            "retailerId" => $retailerId,
        ]);
    } catch (PDOException $e) {
        // The catalogue has a unique key on (brand, name), so renaming one
        // entry onto another is a collision rather than a server fault.
        if ($e->getCode() === "23000") {
            http_response_code(409);
            echo json_encode([
                "error" => "Another entry already uses that brand and model.",
            ]);
            return;
        }
        fail_json(500, "Could not save that IEM.", $e, "admin/iems.php");
    }
}


function iems_exists($pdo, $id) {
    $stmt = $pdo->prepare("SELECT 1 FROM iems WHERE id = ?");
    $stmt->execute([$id]);
    return (bool)$stmt->fetchColumn();
}


function iems_retailer_exists($pdo, $id) {
    $stmt = $pdo->prepare("SELECT 1 FROM retailers WHERE retailer_id = ?");
    $stmt->execute([$id]);
    return (bool)$stmt->fetchColumn();
}


/**
 * http and https only.
 *
 * The same rule the frontend applies in safeUrl(): this value becomes an
 * anchor's href on the recommendations page, and a "javascript:..."
 * address there is a working script the moment somebody clicks Buy.
 * Checked on the way in as well as on the way out, because a value that
 * is only ever filtered at render time is one render away from being
 * trusted.
 */
function iems_link_is_safe($url) {
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    return $scheme === "http" || $scheme === "https";
}


function iems_clean($value, $max) {
    if (!is_string($value)) return "";
    $value = preg_replace('/[\x00-\x1F\x7F]+/u', " ", $value);
    return mb_substr(trim(preg_replace('/\s{2,}/u', " ", $value)), 0, $max);
}
