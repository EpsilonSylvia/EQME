/**
 * Hear what each pre-quiz answer means, by clicking it.
 *
 * Two of the six written questions describe sound, and both are far easier
 * to answer by ear than by reading. Picking an option plays a demonstration
 * in a small panel in the corner.
 *
 *   "What do you listen to most?"   plays a track of that genre, pulled
 *                                   live from the Audius catalogue
 *
 *   "Which describes your ideal     plays ONE clip with that voicing
 *    sound?"                        applied through the EQ
 *
 * The second is the more useful of the two, and the reason it uses a single
 * clip is the same reason the listening test switches in place rather than
 * restarting: comparing two voicings on two different pieces of music
 * compares the music. Same clip, different EQ, and the difference is the
 * only thing that changed.
 *
 * WHAT THESE GAINS ARE NOT
 * The demo voicings below are illustrative and deliberately exaggerated —
 * they are chosen to be obvious over a few seconds on a laptop speaker.
 * They are NOT the scoring weights in api/pre_quiz.php, which stay on the
 * server and are never sent to the browser precisely so that nobody can
 * answer strategically. Someone reading this file learns that "warm" means
 * more bass, which is the entire point of letting them hear it; they learn
 * nothing about what the answer is worth.
 *
 * Shares the audio graph in songSearch.js, so a preview and the
 * results-screen player can never play over each other.
 */

// Audius genre names, in preference order per option. Tried in turn because
// a small catalogue can have nothing trending in a narrow genre today.
const PREVIEW_GENRES = {
  hiphop: ["Hip-Hop/Rap", "R&B/Soul", "Electronic"],
  rock: ["Rock", "Metal", "Alternative"],
  classical: ["Jazz", "Classical", "Acoustic"],
  pop: ["Pop", "Electronic"],
};

// If trending-by-genre comes back empty for every genre above, fall back to
// an ordinary keyword search. Slower and less on-the-nose, but it is the
// difference between a demonstration and a dead button.
const PREVIEW_KEYWORDS = {
  hiphop: "hip hop beat",
  rock: "rock guitar",
  classical: "jazz piano",
  pop: "pop",
};

// The voicing demos play whatever the genre question last played, so the
// listener hears the four tunings on music they just told us they like.
// This is only the fallback for when they have not answered that question
// yet -- short, already on the server, and starts almost immediately.
const PREVIEW_CLIP = "data/audio/samples/sample1.mp3";

// Set by the genre preview, read by the voicing previews.
let previewTrackUrl = null;
let previewTrackLabel = null;

const PREVIEW_VOICINGS = {
  warm: { bassGain: 5, presenceGain: 0, trebleGain: -2 },
  balanced: { bassGain: 0, presenceGain: 0, trebleGain: 0 },
  bright: { bassGain: -1, presenceGain: 1, trebleGain: 5 },
  vshape: { bassGain: 4, presenceGain: -3, trebleGain: 4 },
};

// Previews now loop rather than stopping themselves.
//
// They used to cut off after twelve seconds, on the reasoning that a
// questionnaire is not an audition. That was wrong for the question it
// matters most on: comparing "warm" against "bright" takes as long as it
// takes, and a clip that dies mid-comparison forces a re-click and
// restarts the music somewhere else. The listener decides when they have
// heard enough — by picking a different option, clicking the same one
// again, or pressing stop.
let previewToken = 0;      // cancels a slow fetch whose option was replaced

// What is sounding right now, as question id and option value. Clicking
// the same option twice means stop: without this a second click on an
// already-selected radio is simply ignored by the browser, so there was
// no way to turn a preview off except by choosing a different answer.
let previewPlaying = null;


/**
 * Play a demonstration for one answer, if that answer has one.
 *
 * Unknown questions and unknown options fall through silently. Four of the
 * six questions have no natural sound — "where do you usually listen" is
 * not a thing you can play — and inventing audio for them would teach the
 * listener something false.
 */
async function quizPreview(questionId, optionValue) {
  if (questionId !== "signature" && questionId !== "genre") return;

  // Clicking the option that is already sounding turns it off. The answer
  // stays selected -- stopping the demonstration is not the same as
  // changing your mind about the answer.
  if (previewPlaying
      && previewPlaying.question === questionId
      && previewPlaying.option === optionValue
      && songEl && !songEl.paused) {
    previewStop();
    return;
  }

  previewPlaying = { question: questionId, option: optionValue };

  if (questionId === "signature") {
    previewVoicing(optionValue);
    return;
  }
  await previewGenre(optionValue);
}


/* ───────────────────────────── voicings ───────────────────────────────── */

function previewVoicing(value) {
  const gains = PREVIEW_VOICINGS[value];
  if (!gains) return;

  const label = {
    warm: "Warm and full",
    balanced: "Balanced and natural",
    bright: "Bright and detailed",
    vshape: "Punchy bass and sparkly highs",
  }[value] || "Preview";

  // Whatever the genre question played, if it played anything. Hearing the
  // four tunings on music the listener just chose beats hearing them on a
  // clip we picked, and it stops the questionnaire jumping between two
  // unrelated songs as you work down it.
  const url = previewTrackUrl || PREVIEW_CLIP;
  const subtitle = previewTrackLabel || "same clip, different tuning";

  previewPlay(url, gains, label, subtitle);
}


/* ────────────────────────────── genres ────────────────────────────────── */

// How many different tracks to try before admitting defeat.
//
// Audius is decentralised: a track lives on a content node run by whoever
// chose to host it, and any one of those can be slow or down while the
// rest of the catalogue is fine. Testers saw exactly this -- most tracks
// played, some took a while, and one particular track never would. Trying
// the next track is the right response, because the catalogue is not
// broken, one node is.
const PREVIEW_ATTEMPTS = 3;

// How long to let a track buffer before giving up on it.
//
// Was nine seconds, on the reasoning that abandoning a slow-but-working
// node too early is worse than waiting. True in isolation, wrong in
// aggregate: with three attempts, three slow nodes meant twenty-seven
// seconds of a listener staring at "trying another". Three and a half
// seconds still clears a node that is merely slow, and bounds the whole
// sequence at about ten.
const PREVIEW_LOAD_TIMEOUT_MS = 3500;


/* ───────────────────────────── prewarming ─────────────────────────────
 *
 * The delay before a preview starts was never the audio. It was the two
 * or three Audius lookups in front of it: a trending-by-genre call, maybe
 * a second genre, maybe a keyword search, each a round trip to a public
 * node, all of them starting only once the listener clicked.
 *
 * None of that depends on which option is clicked, so none of it has to
 * wait for the click. The six questions take a moment to read; the
 * lookups happen during that moment instead, in parallel, and a click
 * then goes straight to fetching audio.
 *
 * Only the lookups are prewarmed, not the audio. Warming four full tracks
 * would have the browser pulling several megabytes it will mostly never
 * play, competing with the listening test's own downloads -- slower
 * overall, to make one click faster.
 */

const previewCandidateCache = new Map();

// Audio held in memory, ready to play the instant an option is clicked.
// value -> { url: blob: URL, title, artist }
const previewReady = new Map();

// How much of each track to pull in advance.
//
// Audius answers a Range request with 206 and exactly this many bytes,
// which at 192 kbps is about twenty seconds of audio -- a preview, and
// the previews loop anyway, so the truncation is not a limitation. Four
// genre options is around two megabytes in total, fetched while six
// questions are being read.
//
// A truncated MP3 is not a broken one. The decoder plays what is there
// and stops; there is no header at the end that its absence invalidates.
const PREVIEW_PREFETCH_BYTES = 500000;


/**
 * Fetch the questions' preview audio before anyone asks for it.
 *
 * Two stages, and the second is the one that makes a click instant.
 * First the Audius lookups, which are cheap JSON. Then the first
 * candidate's opening seconds, pulled into a blob so that clicking
 * touches no network at all.
 *
 * Deliberately sequential. Four concurrent track downloads would
 * compete with the listening test's own prefetch -- which is fetching
 * four-megabyte songs at the same moment -- and make the thing we are
 * optimising slower. One at a time still finishes well inside the time
 * it takes to answer six questions.
 *
 * Safe to call more than once; anything already done or in flight is
 * skipped. Every failure is silent and leaves the option to fall back
 * to the old path, because this is an optimisation and an optimisation
 * that breaks the feature when it fails is not one.
 */
async function quizPreviewWarm() {
  for (const value of Object.keys(PREVIEW_GENRES)) {
    if (previewReady.has(value) || previewCandidateCache.has(value)) continue;

    const lookup = previewFindTracks(value).then(hits => {
      if (!hits.length) previewCandidateCache.delete(value);
      return hits;
    }).catch(() => {
      previewCandidateCache.delete(value);
      return [];
    });

    previewCandidateCache.set(value, lookup);

    const hits = await lookup;
    if (hits.length) await previewPrefetch(value, hits[0]);
  }
}


/**
 * Pull the opening of one track into memory.
 *
 * Only a 206 is accepted. A server that ignores the Range header answers
 * 200 and starts sending the whole file, which for four tracks would be
 * twenty megabytes or more at page load -- worse than the delay being
 * fixed. In that case the response is abandoned and the option keeps the
 * old behaviour.
 */
async function previewPrefetch(value, track) {
  const url = AUDIUS_HOST + "/v1/tracks/"
    + encodeURIComponent(track.id) + "/stream?app_name="
    + encodeURIComponent(AUDIUS_APP);

  const controller = new AbortController();

  try {
    const res = await fetch(url, {
      signal: controller.signal,
      headers: { Range: "bytes=0-" + (PREVIEW_PREFETCH_BYTES - 1) },
    });

    if (res.status !== 206) {
      controller.abort();
      return;
    }

    const blob = await res.blob();
    if (!blob.size) return;

    previewRelease(value);
    previewReady.set(value, {
      url: URL.createObjectURL(blob),
      title: track.title || "Untitled",
      artist: (track.user && track.user.name) || "Audius",
    });
  } catch (err) {
    // An abort lands here too, which is why this says nothing alarming.
    console.warn("Preview prefetch skipped:", err && err.message);
  }
}


/** Let go of a blob we are replacing, so the memory is not held forever. */
function previewRelease(value) {
  const held = previewReady.get(value);
  if (held) URL.revokeObjectURL(held.url);
  previewReady.delete(value);
}


async function previewGenre(value) {
  const token = ++previewToken;

  // The whole point of the prefetch. The audio is already in memory, so
  // this plays on the same tick as the click -- no lookup, no stream
  // request, nothing to wait for and nothing to fail.
  const ready = previewReady.get(value);
  if (ready) {
    previewTrackUrl = ready.url;
    previewTrackLabel = ready.title + " — " + ready.artist;
    previewPlay(ready.url, null, ready.title, ready.artist);
    return;
  }

  previewShow("Finding a track...", "");

  // Nothing prefetched for this option: the warm never ran, or it failed,
  // or the server refused a partial request. Fall back to fetching on
  // demand, which is what this always used to do.
  //
  // Usually the lookup at least is already resolved, in which case this
  // awaits a settled promise and the click goes straight to the audio.
  if (!previewCandidateCache.has(value)) {
    previewCandidateCache.set(value, previewFindTracks(value));
  }

  let candidates = [];
  try {
    candidates = await previewCandidateCache.get(value);
  } catch (err) {
    console.error("Audius preview lookup failed:", err);
  }

  // A cached empty result would make this option permanently dead, so a
  // miss is forgotten rather than kept.
  if (!candidates.length) previewCandidateCache.delete(value);

  // The listener changed their mind while this was in flight. Playing now
  // would contradict what is on screen.
  if (token !== previewToken) return;

  if (!candidates.length) {
    previewShow("Could not reach the music catalogue", "try again in a moment");
    return;
  }

  for (let attempt = 0; attempt < Math.min(PREVIEW_ATTEMPTS, candidates.length); attempt++) {
    const track = candidates[attempt];
    const url = AUDIUS_HOST + "/v1/tracks/"
      + encodeURIComponent(track.id) + "/stream";

    const title = track.title || "Untitled";
    const artist = (track.user && track.user.name) || "Audius";

    previewShow(title, attempt === 0 ? artist : artist + " (trying another)");

    const played = await previewTryPlay(url, null, title, artist, token);
    if (played === "cancelled") return;

    if (played === true) {
      // Remembered so the voicing question can demonstrate its four
      // tunings on this track rather than on a clip of our choosing.
      previewTrackUrl = url;
      previewTrackLabel = title + " — " + artist;
      return;
    }

    console.warn("Audius track would not play, trying another:", title, url);
  }

  previewShow("Those tracks would not load", "the host may be busy — try again");
}


/**
 * Several candidates, shuffled, rather than a single pick.
 *
 * Returning a list is what makes retrying possible: the caller can move on
 * to the next one without going back to the network for another search.
 */
async function previewFindTracks(value) {
  for (const genre of (PREVIEW_GENRES[value] || [])) {
    const hits = await previewFetch("/v1/tracks/trending?genre="
      + encodeURIComponent(genre));
    if (hits.length) return previewShuffle(hits);
  }

  const keyword = PREVIEW_KEYWORDS[value];
  if (keyword) {
    const hits = await previewFetch("/v1/tracks/search?query="
      + encodeURIComponent(keyword));
    if (hits.length) return previewShuffle(hits);
  }

  // An array, not null. The caller reads .length before anything else.
  return [];
}


async function previewFetch(path) {
  const url = AUDIUS_HOST + path
    + "&app_name=" + encodeURIComponent(AUDIUS_APP) + "&limit=10";

  try {
    const res = await fetch(url);
    if (!res.ok) return [];
    const data = await res.json();
    return (data.data || []).filter(t => t && t.id && t.is_streamable !== false);
  } catch (err) {
    console.error("Audius preview lookup failed:", err);
    return [];
  }
}


/**
 * Shuffled, so clicking an option twice is not a pointless repeat and the
 * demonstration does not become one song.
 *
 * Fisher-Yates rather than sort(() => Math.random() - 0.5), which is the
 * common shortcut and is not a uniform shuffle.
 */
function previewShuffle(hits) {
  const out = hits.slice();
  for (let i = out.length - 1; i > 0; i--) {
    const j = Math.floor(Math.random() * (i + 1));
    [out[i], out[j]] = [out[j], out[i]];
  }
  return out;
}


/**
 * Load a track and start it, reporting whether it actually worked.
 *
 * Resolves true if it plays, false if it fails or takes too long, and
 * "cancelled" if the listener picked something else while we waited.
 *
 * Why this is not just `el.play()`: play() resolves as soon as playback is
 * permitted, which can be before any audio has arrived. A track on a dead
 * content node resolves happily and then sits in silence. Waiting for
 * `canplay` is what distinguishes "playing" from "allowed to play".
 */
function previewTryPlay(url, gains, title, artist, token) {
  return new Promise(resolve => {
    songEnsureGraph();

    if (songCtx.state === "suspended") songCtx.resume();

    let settled = false;
    const finish = result => {
      if (settled) return;
      settled = true;
      window.clearTimeout(timer);
      songEl.removeEventListener("loadeddata", onReady);
      songEl.removeEventListener("canplay", onReady);
      songEl.removeEventListener("error", onFail);
      resolve(result);
    };

    const onReady = () => {
      if (token !== previewToken) return finish("cancelled");
      songSetGains(gains);
      songEl.play().then(() => {
        previewShow(title, artist);
        finish(true);
      }).catch(() => finish(false));
    };

    const onFail = () => finish(false);

    const timer = window.setTimeout(() => finish(false), PREVIEW_LOAD_TIMEOUT_MS);

    // loadeddata as well as canplay. canplay waits until the browser
    // thinks it can play a little way without stalling; loadeddata fires
    // as soon as the first frame of audio exists. On a slow connection
    // that difference is seconds of silence, and a demonstration that
    // starts late is one nobody waits for.
    songEl.addEventListener("loadeddata", onReady, { once: true });
    songEl.addEventListener("canplay", onReady, { once: true });
    songEl.addEventListener("error", onFail, { once: true });

    // Loop, so a comparison can take as long as the listener needs.
    songEl.loop = true;
    songEl.preload = "auto";
    songEl.src = url;
    songEl.load();
  });
}


/* ────────────────────────────── playback ──────────────────────────────── */

function previewPlay(url, gains, title, subtitle) {
  songEnsureGraph();

  if (songCtx.state === "suspended") {
    // Called from a click, so the browser permits this. Not awaited: the
    // resume resolves quickly and making every caller async to wait for it
    // would gain nothing.
    songCtx.resume();
  }

  // Already playing this track? Change the tuning and leave the music
  // alone. This is the same reasoning as the A/B switch in the listening
  // test: restarting means comparing a sound against a memory of a sound,
  // which is the comparison people are worst at. Switching in place, mid
  // phrase, makes the difference between "warm" and "bright" obvious.
  // Resolved before comparing: the element reports .src as an absolute URL
  // while PREVIEW_CLIP is a relative path, so comparing them raw would
  // never match for the local clip and it would restart on every click.
  if (songEl.src === new URL(url, window.location.href).href && !songEl.paused) {
    songSetGains(gains);
    previewShow(title, subtitle);
    return;
  }

  songSetGains(gains);
  songEl.loop = true;
  songEl.src = url;

  songEl.play().then(() => {
    previewShow(title, subtitle);
  }).catch(err => {
    console.error("Preview playback failed:", err);
    previewShow("That preview would not play", "");
  });
}


function previewStop() {
  previewToken++;                    // abandons anything still loading
  previewPlaying = null;

  if (songEl) {
    songEl.pause();
    songEl.loop = false;
  }
  previewHide();
}


/* ──────────────────────────────── panel ───────────────────────────────── */

function previewPanel() {
  let panel = document.getElementById("quiz-preview");
  if (panel) return panel;

  panel = document.createElement("div");
  panel.id = "quiz-preview";
  panel.className = "quiz-preview";
  panel.innerHTML = `
      <div class="qp-bars"><span></span><span></span><span></span><span></span></div>
      <div class="qp-text">
        <div class="qp-title" id="qp-title"></div>
        <div class="qp-sub" id="qp-sub"></div>
        <!-- Said plainly, because clicking an already-selected radio to
             stop the music is not a thing anyone would guess at. -->
        <div class="qp-hint">Looping &middot; click the answer again to stop</div>
      </div>
      <button class="qp-stop" id="qp-stop" aria-label="Stop preview">✕</button>`;

  document.body.appendChild(panel);
  panel.querySelector("#qp-stop").addEventListener("click", previewStop);
  return panel;
}


function previewShow(title, subtitle) {
  const panel = previewPanel();
  // Text, not HTML: the title and artist come from whoever uploaded the
  // track, and this panel is built by string concatenation above.
  panel.querySelector("#qp-title").textContent = title || "";
  panel.querySelector("#qp-sub").textContent = subtitle || "";
  panel.classList.add("is-open");
}


function previewHide() {
  const panel = document.getElementById("quiz-preview");
  if (panel) panel.classList.remove("is-open");
}
