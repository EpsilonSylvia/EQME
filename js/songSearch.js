/**
 * Hear your profile on a song you choose.
 *
 * Shown after the ten questions are answered, never during them. The test
 * itself keeps its curated tracks because a measuring instrument needs
 * controlled stimuli -- one listener's profile is only comparable to
 * another's if both were measured on the same material. Once the profile
 * exists that constraint is gone, and playing it against music the listener
 * actually likes is the clearest demonstration of what it means.
 *
 * WHY A MEDIA ELEMENT AND NOT A DECODED BUFFER
 * The rest of the test decodes each track into an AudioBuffer, which is
 * what makes the waveform, the click-to-seek and the loudness matching
 * possible. That path needs fetch(), and fetch() is governed by
 * connect-src. Audius is decentralised: a stream request redirects to
 * whichever content node holds the file, on domains run by independent
 * operators, so there is no fixed hostname to allow. An <audio> element is
 * governed by media-src instead, which we can open safely because it only
 * says where audio may be loaded from and grants nothing the other way.
 *
 * The cost of that choice is real and worth stating: no waveform and no
 * loudness matching here. This is a listening demonstration, not a
 * measurement, so neither is load-bearing.
 *
 * Self-contained on purpose. If Audius is unreachable, or this file fails
 * to load at all, the listening test and the results are unaffected.
 */

const AUDIUS_HOST = "https://discoveryprovider.audius.co";
const AUDIUS_APP = "EqualizeME";

// Discovery nodes are independent and occasionally return an empty list for
// a query another node answers. Worth one retry before telling the user
// there is nothing there.
const SEARCH_RETRIES = 2;

const SEARCH_LIMIT = 8;

// crossOrigin="anonymous" is not optional. Without it the Web Audio graph
// treats the stream as tainted and outputs silence -- audio that plays but
// cannot be processed, which looks like a bug in the EQ rather than a
// permissions problem.
const CROSS_ORIGIN = "anonymous";

let songCtx = null;
let songEl = null;
let songFilters = [];
let songProfile = null;      // the listener's learned gains
let songEqOn = true;         // profile applied, or flat

// One audio graph, two users: the results-screen player above, and the
// pre-quiz previews below. Sharing it rather than building a second means
// one AudioContext, one media element, and no chance of both playing at
// once -- starting either stops the other, which is what a listener would
// expect anyway.
let songGains = null;        // whatever the filters should currently be set to


/**
 * The profile, in the shape the filters expect.
 *
 * showDoneScreen() hands over whatever the server returned, which is keyed
 * bassGain / trebleGain / presenceGain -- the same keys EQ_BANDS uses.
 */
function songSetProfile(profile) {
  songProfile = profile || null;

  const panel = document.getElementById("song-search");
  if (panel) panel.hidden = !songProfile;

  // Fill the list straight away. The panel appears the moment the test
  // ends, and an empty box next to a fresh profile invites the listener to
  // type a chart song, find nothing, and decide the feature is broken.
  if (songProfile) {
    songTrending();
  }
}


function songAudioContext() {
  if (!songCtx) {
    const Ctor = window.AudioContext || window.webkitAudioContext;
    songCtx = new Ctor();
  }
  return songCtx;
}


/**
 * Build the element and the filter chain once, then reuse them.
 *
 * createMediaElementSource can only be called once per element, so the
 * element has to outlive any single track -- changing songs means changing
 * .src, not building a new graph.
 */
function songEnsureGraph() {
  if (songEl) return;

  const ctx = songAudioContext();

  songEl = new Audio();
  songEl.crossOrigin = CROSS_ORIGIN;
  songEl.preload = "none";

  let node = ctx.createMediaElementSource(songEl);

  songFilters = [];
  for (const spec of EQ_BANDS) {
    const filter = ctx.createBiquadFilter();
    filter.type = spec.type;
    filter.frequency.value = spec.frequency;
    filter.Q.value = spec.Q;
    filter.gain.value = 0;
    filter._gainKey = spec.gainKey;
    node.connect(filter);
    node = filter;
    songFilters.push(filter);
  }

  node.connect(ctx.destination);

  // No permanent "error" listener here on purpose.
  //
  // There used to be one, reporting a failure to the status line. It has
  // to go now that loading is retried: it would fire on every failed
  // attempt and overwrite "trying again" with "would not load", and
  // clearing src to force a reload fires an error event of its own — so
  // a retry that was about to succeed would still look like a failure.
  //
  // songLoadAndPlay() attaches its own listener per attempt and is the
  // only thing that decides whether a track failed.

  songEl.addEventListener("ended", () => songUpdateButtons());
  songEl.addEventListener("play", () => songUpdateButtons());
  songEl.addEventListener("pause", () => songUpdateButtons());

  songApplyEq();
}


/**
 * Set the filters to a given set of gains, or flatten them.
 *
 * Ramped rather than assigned, for the same reason the listening test ramps
 * them: a bare assignment steps the coefficient and clicks audibly, and the
 * click would be the most noticeable thing about the comparison.
 */
function songSetGains(gains) {
  songGains = gains || null;

  if (!songCtx || !songFilters.length) return;

  const at = songCtx.currentTime + 0.02;
  for (const filter of songFilters) {
    const target = songGains ? Number(songGains[filter._gainKey] ?? 0) : 0;
    filter.gain.linearRampToValueAtTime(target, at);
  }
}


/** The results-screen player's own rule: profile applied, or flat. */
function songApplyEq() {
  songSetGains(songEqOn ? songProfile : null);
}


function songStatus(text, kind = "") {
  const el = document.getElementById("song-status");
  if (!el) return;
  el.textContent = text || "";
  el.className = "song-status" + (kind ? " " + kind : "");
}


/**
 * What is popular on Audius right now, with no search term.
 *
 * Shown when the panel opens, so it starts with something to click rather
 * than an empty box. Audius is a catalogue of independent music -- a
 * listener who types the name of a chart song finds nothing and concludes
 * the feature is broken, when it is working exactly as it can. Leading
 * with what is actually there sets the expectation before they type.
 */
async function songTrending() {
  songStatus("Loading what's popular...");

  const hits = await songFetchResults(null);

  if (!hits.length) {
    songStatus("Could not reach the music catalogue. Try again in a moment.");
    return;
  }

  songStatus("Popular on Audius right now — or search for something specific.");
  songRenderResults(hits);
}


async function songSearch(event) {
  if (event) event.preventDefault();

  const input = document.getElementById("song-query");
  const query = (input ? input.value : "").trim();

  // An empty box means "show me anything", not an error.
  if (!query) {
    await songTrending();
    return;
  }

  songStatus("Searching...");

  let hits = [];
  for (let attempt = 0; attempt <= SEARCH_RETRIES && !hits.length; attempt++) {
    hits = await songFetchResults(query);
  }

  if (!hits.length) {
    songStatus("Nothing found. Audius is a catalogue of independent music, "
      + "so a chart song may genuinely not be there — try a genre or a mood.");
    songRenderResults([]);
    return;
  }

  songStatus("");
  songRenderResults(hits);
}


/**
 * Search results, or the trending list when there is no query.
 *
 * One function for both because everything after the URL is identical —
 * the same filtering, the same failure handling, the same shape back.
 */
function songResultsUrl(query) {
  const tail = "&app_name=" + encodeURIComponent(AUDIUS_APP)
    + "&limit=" + SEARCH_LIMIT;

  return query
    ? AUDIUS_HOST + "/v1/tracks/search?query=" + encodeURIComponent(query) + tail
    : AUDIUS_HOST + "/v1/tracks/trending?time=week" + tail;
}


async function songFetchResults(query) {
  const url = songResultsUrl(query);

  try {
    const res = await fetch(url);
    if (!res.ok) return [];

    const data = await res.json();

    // is_streamable is false for tracks that exist in the catalogue but
    // cannot be played -- gated, deleted, or still uploading. Offering one
    // would produce a result that silently does nothing when clicked.
    return (data.data || []).filter(t => t && t.id && t.is_streamable !== false);
  } catch (err) {
    console.error("Audius search failed:", err);
    return [];
  }
}


function songRenderResults(tracks) {
  const list = document.getElementById("song-results");
  if (!list) return;

  if (!tracks.length) {
    list.innerHTML = "";
    return;
  }

  // Everything here is written by strangers who upload to Audius, so every
  // field is escaped. escapeHtml() lives in script.js, which is loaded
  // before this file on every page that uses it.
  list.innerHTML = tracks.map(track => `
      <button class="song-result" data-id="${escapeHtml(track.id)}">
        <span class="song-title">${escapeHtml(track.title || "Untitled")}</span>
        <span class="song-artist">${escapeHtml(
          (track.user && track.user.name) || "Unknown artist")}</span>
        <span class="song-length">${songDuration(track.duration)}</span>
      </button>`).join("");

  list.querySelectorAll(".song-result").forEach(button => {
    button.addEventListener("click", () => songPlay(button.dataset.id,
      button.querySelector(".song-title").textContent,
      button.querySelector(".song-artist").textContent));
  });
}


function songDuration(seconds) {
  const s = Math.max(0, Math.floor(Number(seconds) || 0));
  return Math.floor(s / 60) + ":" + String(s % 60).padStart(2, "0");
}


async function songPlay(id, title, artist) {
  if (!id) return;

  songEnsureGraph();

  // A browser will not start an AudioContext until the user has interacted
  // with the page. This runs from a click, so resuming here is allowed --
  // but it is still worth awaiting, because a suspended context produces
  // silence with no error.
  if (songCtx.state === "suspended") {
    await songCtx.resume();
  }

  const url = AUDIUS_HOST + "/v1/tracks/" + encodeURIComponent(id) + "/stream";
  songApplyEq();

  const nowPlaying = document.getElementById("song-now-playing");
  if (nowPlaying) nowPlaying.textContent = title + " — " + artist;

  for (let attempt = 1; attempt <= PLAY_ATTEMPTS; attempt++) {
    songStatus(attempt === 1 ? "Loading..." : "Still loading, trying again...");

    if (await songLoadAndPlay(url)) {
      songStatus("");
      songUpdateButtons();
      return;
    }
  }

  songStatus("That track would not load. Audius stores music across many "
    + "independent servers and one of them is not answering — try another "
    + "track.", "bad");
  songUpdateButtons();
}


// How many times to try the same track before giving up.
//
// Testers found that a track which refused to play would often play on a
// second click, which is the behaviour to automate rather than to
// document. Audius resolves a stream request to whichever content node
// holds the file, and a retry can land on a healthier one.
const PLAY_ATTEMPTS = 3;

// Long enough for a slow node, short enough that three attempts do not
// leave someone staring at a dead panel for half a minute.
const PLAY_TIMEOUT_MS = 8000;


/**
 * Point the element at a URL and resolve true only once it really plays.
 *
 * The distinction that matters: play() resolves as soon as playback is
 * PERMITTED, which happens before any audio has arrived. A track on a
 * node that never responds resolves successfully and then sits in
 * silence, so the old code reported success and the listener heard
 * nothing. Waiting for canplay is what separates "playing" from "allowed
 * to play".
 */
function songLoadAndPlay(url) {
  return new Promise(resolve => {
    let settled = false;

    const finish = result => {
      if (settled) return;
      settled = true;
      window.clearTimeout(timer);
      songEl.removeEventListener("canplay", onReady);
      songEl.removeEventListener("error", onFail);
      resolve(result);
    };

    const onReady = () => {
      songEl.play().then(() => finish(true)).catch(() => finish(false));
    };
    const onFail = () => finish(false);

    const timer = window.setTimeout(() => finish(false), PLAY_TIMEOUT_MS);

    songEl.addEventListener("canplay", onReady, { once: true });
    songEl.addEventListener("error", onFail, { once: true });

    // Reassigning the same src does not always restart a load, so the
    // element is cleared first. Without this a retry would sit waiting
    // for a canplay event that never fires because nothing was fetched.
    // loop is reset here because the element is shared with the pre-quiz
    // previews, which set it. Without this a chosen track would repeat
    // forever because an earlier preview happened to turn looping on.
    songEl.loop = false;

    songEl.removeAttribute("src");
    songEl.load();
    songEl.src = url;
    songEl.load();
  });
}


function songToggleEq() {
  songEqOn = !songEqOn;
  songApplyEq();
  songUpdateButtons();
}


function songTogglePlay() {
  if (!songEl || !songEl.src) return;
  if (songEl.paused) {
    songEl.play().catch(err => console.error(err));
  } else {
    songEl.pause();
  }
}


function songUpdateButtons() {
  const eqBtn = document.getElementById("song-eq-toggle");
  if (eqBtn) {
    eqBtn.textContent = songEqOn ? "Your profile" : "Flat (no EQ)";
    eqBtn.classList.toggle("is-on", songEqOn);
  }

  const playBtn = document.getElementById("song-play-toggle");
  if (playBtn) {
    const playing = songEl && !songEl.paused && songEl.src;
    playBtn.textContent = playing ? "❚❚ Pause" : "▶ Play";
    playBtn.disabled = !(songEl && songEl.src);
  }
}


/**
 * Stop and forget, so leaving the results screen does not leave music on.
 */
function songStop() {
  if (songEl) {
    songEl.pause();
    songEl.removeAttribute("src");
    songEl.load();
  }
  songUpdateButtons();
}
