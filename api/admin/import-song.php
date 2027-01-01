<?php

/**
 * Add a song by pasting a link to it.
 *
 * POST {"url": "https://..."} with a CSRF token in the X-CSRF-Token
 * header. Downloads the file to data/audio/samples and returns the local
 * path, the same shape upload-song.php returns.
 *
 * WHY IT DOWNLOADS INSTEAD OF LINKING
 * Storing the remote URL and letting each listener stream from it would
 * be less work and much worse. The listening test needs the decoded
 * samples -- the waveform is drawn from them, the click-to-seek depends
 * on knowing the length, and the loudness matching measures them. All of
 * that needs fetch(), which is governed by connect-src, and a policy that
 * allowed fetching from anywhere would hand an injected script a channel
 * to send data out of. Downloading once makes the file same-origin, so
 * every feature works and the policy stays shut.
 *
 * It also means the test does not depend on somebody else's server
 * staying up during a defence.
 */

require_once __DIR__ . "/../session.php";
require_once __DIR__ . "/../csrf.php";
require_once __DIR__ . "/../rate_limit.php";
require_once __DIR__ . "/../roles.php";
require_once __DIR__ . "/../audio_samples.php";
start_secure_session();
header("Content-Type: application/json");

require_admin();

$body = json_decode(file_get_contents("php://input"), true);
csrf_verify_or_fail($_SERVER["HTTP_X_CSRF_TOKEN"] ?? null);

const IMPORT_MAX_BYTES = 12 * 1024 * 1024;
const IMPORT_TIMEOUT_SECONDS = 45;

// Extensions we are willing to write, keyed by what the remote server
// says it is sending. The response's own Content-Type decides, not the
// URL -- a link ending in .mp3 proves nothing about what comes back.
const IMPORT_TYPES = [
    "audio/mpeg" => "mp3",
    "audio/mp3" => "mp3",
    "audio/wav" => "wav",
    "audio/x-wav" => "wav",
    "audio/ogg" => "ogg",
    "audio/mp4" => "m4a",
    "audio/x-m4a" => "m4a",
    "video/mp4" => "mp4",
    "video/webm" => "webm",
];

$uploadKey = rate_limit_key("user:" . $_SESSION["user_id"]);
if (!rate_limit_check("import_song", UPLOAD_SONG_MAX_ATTEMPTS,
                      UPLOAD_SONG_WINDOW_SECONDS, $uploadKey)) {
    http_response_code(429);
    echo json_encode(["error" => "Too many imports in a short time. Wait a few minutes."]);
    exit;
}
rate_limit_record("import_song", $uploadKey);

$url = is_string($body["url"] ?? null) ? trim($body["url"]) : "";

$rejection = import_reject_reason($url);
if ($rejection !== null) {
    http_response_code(400);
    echo json_encode(["error" => $rejection]);
    exit;
}

$fetched = import_fetch($url);
if (isset($fetched["error"])) {
    http_response_code(400);
    echo json_encode(["error" => $fetched["error"]]);
    exit;
}

$extension = $fetched["extension"];
$slug = import_slug($body["title"] ?? "", $url);
$relativePath = AS_SAMPLE_ROOT . $slug . "-" . time() . "." . $extension;
$destination = __DIR__ . "/../../" . $relativePath;

if (!as_path_is_safe($relativePath)) {
    http_response_code(500);
    echo json_encode(["error" => "Could not build a safe filename."]);
    exit;
}

if (file_put_contents($destination, $fetched["body"]) === false) {
    error_log("admin/import-song.php: could not write " . $destination);
    http_response_code(500);
    echo json_encode(["error" => "Downloaded it, but could not save the file."]);
    exit;
}

echo json_encode([
    "status" => "ok",
    "filePath" => $relativePath,
    "bytes" => strlen($fetched["body"]),
]);


/**
 * Why this URL will not be fetched, or null if it is acceptable.
 *
 * The check that matters is the last one. A server that fetches whatever
 * address it is handed can be pointed inward -- at 127.0.0.1, at a
 * private range, at a cloud provider's metadata service on 169.254.169.254
 * -- and made to read things that are not reachable from outside and to
 * report them back. That is server-side request forgery, and the fact
 * that only an administrator can reach this endpoint reduces the risk
 * without removing it: an administrator's session can be borrowed.
 */
function import_reject_reason($url) {
    if ($url === "") {
        return "Paste a link to the audio file.";
    }

    $parts = parse_url($url);
    if (!$parts || empty($parts["scheme"]) || empty($parts["host"])) {
        return "That does not look like a web address.";
    }

    // https only. Plain http would let anyone on the path substitute the
    // file, and this one gets written to the server and played to users.
    if (strtolower($parts["scheme"]) !== "https") {
        return "Only https links are accepted.";
    }

    $host = $parts["host"];

    // Resolve before judging. "localhost" and a hostname that merely
    // points at 127.0.0.1 are the same request as far as the server is
    // concerned, and only one of them looks suspicious as text.
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : gethostbyname($host);

    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        return "Could not resolve that host.";
    }

    if (!filter_var($ip, FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        return "That address is on a private or reserved network, so it "
            . "will not be fetched.";
    }

    return null;
}


/**
 * Download it, refusing anything too large or not audio.
 *
 * The size is checked twice on purpose: once against the Content-Length
 * the server declares, and again against what actually arrived. The
 * header is a claim, and a server that lies about it would otherwise walk
 * straight past the limit.
 */
function import_fetch($url) {
    $context = stream_context_create([
        "http" => [
            "method" => "GET",
            "timeout" => IMPORT_TIMEOUT_SECONDS,
            "follow_location" => 1,
            // Redirects are followed, but not many. A chain of them is
            // how a permitted host hands off to one that would have been
            // refused.
            "max_redirects" => 3,
            "header" => "User-Agent: EqualizeME/1.0\r\n",
        ],
        "ssl" => ["verify_peer" => true, "verify_peer_name" => true],
    ]);

    $body = @file_get_contents($url, false, $context);
    if ($body === false) {
        return ["error" => "Could not download that file. Check the link is "
            . "a direct link to the audio, not to a page about it."];
    }

    $headers = $http_response_header ?? [];
    $type = "";
    $declared = null;
    foreach ($headers as $line) {
        if (stripos($line, "Content-Type:") === 0) {
            $type = strtolower(trim(explode(";", substr($line, 13))[0]));
        }
        if (stripos($line, "Content-Length:") === 0) {
            $declared = (int)trim(substr($line, 15));
        }
    }

    if ($declared !== null && $declared > IMPORT_MAX_BYTES) {
        return ["error" => "That file is " . round($declared / 1048576, 1)
            . " MB. The limit is " . (IMPORT_MAX_BYTES / 1048576) . " MB."];
    }

    if (strlen($body) > IMPORT_MAX_BYTES) {
        return ["error" => "That file is larger than the "
            . (IMPORT_MAX_BYTES / 1048576) . " MB limit."];
    }

    if (!isset(IMPORT_TYPES[$type])) {
        return ["error" => "That link returned " . ($type ?: "no content type")
            . ", not an audio file. Most music pages are not direct links — "
            . "you need the address of the file itself."];
    }

    return ["body" => $body, "extension" => IMPORT_TYPES[$type]];
}


/**
 * A filesystem-safe stem, from the title if given and the URL if not.
 *
 * Same reasoning as upload-song.php: nothing the caller supplies reaches
 * the filesystem verbatim. Here the untrusted text is a URL, which is
 * full of slashes and dots by nature.
 */
function import_slug($title, $url) {
    $source = trim((string)$title);
    if ($source === "") {
        $source = pathinfo(parse_url($url, PHP_URL_PATH) ?: "", PATHINFO_FILENAME);
    }

    $slug = strtolower($source);
    $converted = @iconv("UTF-8", "ASCII//TRANSLIT", $slug);
    if ($converted !== false) {
        $slug = $converted;
    }

    $slug = preg_replace('/[^a-z0-9]+/', "-", $slug);
    $slug = trim($slug, "-");
    $slug = substr($slug, 0, 60);

    return $slug === "" ? "track" : $slug;
}
