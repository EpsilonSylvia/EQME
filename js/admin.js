/**
 * The admin page: assigning songs to the ten listening-test slots.
 *
 * Everything here is convenience. The page draws nothing until the server
 * confirms the account is an administrator, and every request it makes is
 * checked again at the endpoint. Deleting this file would remove the
 * interface and change nobody's permissions.
 */

const ADMIN_API = {
  me: "api/auth/me.php",
  songs: "api/admin/songs.php",
  upload: "api/admin/upload-song.php",
  import: "api/admin/import-song.php",
  iems: "api/admin/iems.php",
};

/**
 * Show the page only to administrators, and send everyone else home.
 *
 * Deliberately quiet about why. Telling a signed-in ordinary user "you are
 * not an administrator" confirms that an admin area exists and that their
 * account is simply the wrong rank for it. Going to the homepage says
 * nothing either way.
 *
 * requireLogin() in script.js has already dealt with signed-out visitors,
 * so anyone reaching here has a session — the only question is the role.
 */
async function guardAdminPage() {
  let me;
  try {
    const res = await fetch(ADMIN_API.me);
    if (!res.ok) return false;          // requireLogin handles the redirect
    me = await res.json();
  } catch (err) {
    // Offline or the server is unreachable. Bouncing to another page that
    // also needs the network would turn one failure into a loop.
    console.error(err);
    return false;
  }

  if (!me.isAdmin) {
    window.location.replace("index.html");
    return false;
  }

  const section = document.getElementById("admin-section");
  if (section) section.hidden = false;
  return true;
}

/**
 * Read a response as JSON, and say what it actually was when it is not.
 *
 * Every call here used to be `await res.json()` inside a try, with the
 * catch reporting "Could not reach the server". That is wrong whenever
 * the server answered perfectly well with something that is not JSON — a
 * PHP error page, or the host's own 500 page — and it turns a specific,
 * fixable error into a vague one. The first thing anyone does with
 * "could not reach the server" is check their internet, which is never
 * the problem.
 */
async function readJson(res) {
  const text = await res.text();
  try {
    return JSON.parse(text);
  } catch (err) {
    const snippet = text.replace(/<[^>]*>/g, " ").replace(/\s+/g, " ").trim();
    throw new Error(
      "Server returned " + res.status + " and not JSON: "
      + (snippet.slice(0, 160) || "(empty response)"));
  }
}


function adminError(message) {
  const el = document.getElementById("admin-error");
  if (el) el.textContent = message || "";
}

async function loadSlots() {
  const list = document.getElementById("slot-list");
  if (!list) return;

  let data;
  try {
    const res = await fetch(ADMIN_API.songs);
    if (!res.ok) {
      adminError("Could not load the song list.");
      return;
    }
    data = await readJson(res);
  } catch (err) {
    adminError(err.message || "Could not reach the server.");
    console.error(err);
    return;
  }

  adminError("");
  list.innerHTML = data.songs.map(buildSlot).join("");
  data.songs.forEach(wireSlot);
}

/**
 * Which question a slot belongs to.
 *
 * The key is "sampleN.wav" and N is the question number — the mapping
 * at_sample_for_question() makes. Parsed rather than stored so the two
 * cannot drift apart in the display.
 */
function slotNumber(sampleKey) {
  const match = /(\d+)/.exec(sampleKey || "");
  return match ? match[1] : "?";
}

function buildSlot(song) {
  const broken = !song.pathIsValid || !song.fileExists;

  const warning = broken
    ? `<p class="slot-warning">${escapeHtml(
        !song.pathIsValid
          ? "This path is not allowed, so the test is falling back to the original file."
          : "No file at this path on the server, so the test is falling back to the original file."
      )}</p>`
    : "";

  // A player, so the person assigning a track can confirm it is the right
  // one without starting a listening test. Only offered when the file is
  // actually there -- an audio element pointing at nothing just fails
  // silently and looks like a bug in the page.
  const preview = broken
    ? ""
    : `<audio controls preload="none" src="${escapeHtml(song.filePath)}"></audio>`;

  return `
    <div class="slot${broken ? " broken" : ""}" data-key="${escapeHtml(song.sampleKey)}">
      <div class="slot-head">
        <span class="slot-number">Question ${escapeHtml(slotNumber(song.sampleKey))}</span>
        <span class="slot-file">${escapeHtml(song.filePath)}</span>
      </div>

      ${warning}

      <div class="slot-fields">
        <div class="field">
          <label>Title</label>
          <input type="text" class="slot-title" value="${escapeHtml(song.title || "")}"
            maxlength="120" placeholder="Song title">
        </div>
        <div class="field">
          <label>Section — leave blank for a whole song</label>
          <input type="text" class="slot-section" value="${escapeHtml(song.section || "")}"
            maxlength="60" placeholder="Chorus">
        </div>
      </div>

      <div class="field slot-markers-field">
        <label>Markers — label then time, separated by commas</label>
        <div class="markers-row">
          <input type="text" class="slot-markers" value="${escapeHtml(song.markers || "")}"
            placeholder="Intro 0:00, Verse 0:34, Chorus 1:12">
          <button type="button" class="slot-detect secondary"${broken ? " disabled" : ""}>Find sections</button>
        </div>
        <p class="field-hint">These appear as flags on the waveform during
          the test. Clicking one jumps the playhead there.
          <strong>Find sections</strong> listens to the track and suggests
          where the parts begin — check them and rename as you like, the
          labels are a guess.</p>
      </div>

      <div class="slot-actions">
        <button class="slot-save">Save</button>
        <button class="slot-choose secondary">Replace audio</button>
        <button class="slot-link secondary">From a link</button>
        <!-- Video is accepted: the browser plays the audio track of an
             MP4 and ignores the picture, so a music video works as a
             song without anything having to convert it first. -->
        <input type="file" class="slot-upload" accept="audio/*,video/*">
        <span class="slot-status"></span>
      </div>

      ${preview}
    </div>`;
}

function wireSlot(song) {
  const el = document.querySelector(`.slot[data-key="${CSS.escape(song.sampleKey)}"]`);
  if (!el) return;

  const status = el.querySelector(".slot-status");
  const fileInput = el.querySelector(".slot-upload");

  const say = (text, kind = "") => {
    status.textContent = text;
    status.className = "slot-status" + (kind ? " " + kind : "");
  };

  // The real input is hidden because file pickers cannot be styled. The
  // visible button forwards the click.
  el.querySelector(".slot-choose").addEventListener("click", () => {
    fileInput.click();
  });

  el.querySelector(".slot-save").addEventListener("click", () => {
    saveSlot(el, song, say);
  });

  const detectBtn = el.querySelector(".slot-detect");
  if (detectBtn) {
    detectBtn.addEventListener("click", () => detectSections(el, song, say, detectBtn));
  }

  fileInput.addEventListener("change", () => {
    if (fileInput.files.length) uploadForSlot(el, song, fileInput.files[0], say);
  });

  const linkBtn = el.querySelector(".slot-link");
  if (linkBtn) {
    linkBtn.addEventListener("click", () => importForSlot(el, song, say));
  }
}

/**
 * Listen to the track and propose where its sections begin.
 *
 * Fills the Markers field but does NOT save. The suggestion is a guess —
 * about the boundaries, and more so about the labels — so it goes where
 * the admin can read it, correct it, and decide. Saving automatically
 * would make a guess look like a fact.
 */
async function detectSections(el, song, say, button) {
  if (typeof autoDetectMarkers !== "function") {
    say("Section detection is not loaded on this page.", "bad");
    return;
  }

  const field = el.querySelector(".slot-markers");
  const previous = field.value;

  button.disabled = true;
  try {
    // The path the row points at, or whatever was just uploaded but not
    // yet saved — otherwise pressing Find sections after an upload would
    // analyse the track being replaced.
    const path = el.dataset.newPath || song.filePath;
    field.value = await autoDetectMarkers(path, text => say(text));

    say("Suggested — check the times, rename if you like, then Save.", "ok");
  } catch (err) {
    console.error("Section detection failed:", err);
    field.value = previous;
    say(err.message || "Could not analyse that track.", "bad");
  } finally {
    button.disabled = false;
  }
}


/**
 * Save the title, section and current file path for one slot.
 *
 * The path is whatever the row already had unless an upload changed it —
 * the field is not editable by hand on purpose. A typed path is a typo
 * waiting to become silence in a listening test, and the endpoint would
 * reject a missing file anyway.
 */
async function saveSlot(el, song, say) {
  const title = el.querySelector(".slot-title").value;
  const section = el.querySelector(".slot-section").value;
  const markers = el.querySelector(".slot-markers").value;

  say("Saving...");

  try {
    const res = await sendWithCsrfRetry(token => fetch(ADMIN_API.songs, {
      method: "PUT",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
      body: JSON.stringify({
        sampleKey: song.sampleKey,
        title,
        section,
        markers,
        filePath: el.dataset.newPath || song.filePath,
        isActive: true,
      }),
    }));

    const data = await readJson(res);
    if (!res.ok) {
      say(data.error || "Could not save.", "bad");
      return;
    }

    say("Saved.", "ok");
    // Reload rather than patch the DOM. The server may have tidied the
    // title, and the file and warning state can both have changed; asking
    // again is shorter than replaying those rules in the browser.
    setTimeout(loadSlots, 700);
  } catch (err) {
    say(err.message || "Could not reach the server.", "bad");
    console.error(err);
  }
}

async function uploadForSlot(el, song, file, say) {
  say(`Uploading ${(file.size / 1048576).toFixed(1)} MB...`);

  const form = new FormData();
  form.append("song", file);
  form.append("title", el.querySelector(".slot-title").value);

  try {
    const res = await sendWithCsrfRetry(token => {
      // The token rides in the body rather than a header: this is a
      // multipart POST, and upload-song.php reads $_POST["csrf_token"].
      form.set("csrf_token", token);
      return fetch(ADMIN_API.upload, { method: "POST", body: form });
    });

    const data = await readJson(res);
    if (!res.ok) {
      say(data.error || "Upload failed.", "bad");
      return;
    }

    // Held on the element rather than saved immediately. Uploading a file
    // and pointing a slot at it are two decisions, and doing the second
    // automatically would make a mis-click irreversible.
    el.dataset.newPath = data.filePath;
    say(data.note || "Uploaded. Press Save to use it.", "ok");
  } catch (err) {
    say(err.message || "Could not reach the server.", "bad");
    console.error(err);
  }
}

/**
 * Add a song by pasting a link to it.
 *
 * The server does the downloading, not the browser, and the file ends up
 * on our own disk. Storing the remote address instead would be less work
 * and would cost the waveform, the seek bar and the loudness matching —
 * all of which need the decoded samples, which need a same-origin file.
 */
async function importForSlot(el, song, say) {
  const url = window.prompt(
    "Paste a direct link to the audio file.\n\n"
    + "It has to be the address of the file itself — ending in .mp3 or "
    + "similar — not a page that plays it. YouTube and Spotify links will "
    + "not work; their terms forbid extracting the audio.");

  if (!url) return;

  say("Downloading on the server...");

  try {
    const res = await sendWithCsrfRetry(token => fetch(ADMIN_API.import, {
      method: "POST",
      headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
      body: JSON.stringify({ url, title: el.querySelector(".slot-title").value }),
    }));

    const data = await readJson(res);
    if (!res.ok) {
      say(data.error || "Could not import that link.", "bad");
      return;
    }

    // Held, not saved — same as an upload. Fetching a file and pointing a
    // slot at it are two decisions.
    el.dataset.newPath = data.filePath;
    say("Imported " + (data.bytes / 1048576).toFixed(1)
      + " MB. Press Save to use it.", "ok");
  } catch (err) {
    say(err.message || "Could not reach the server.", "bad");
    console.error(err);
  }
}


/* ─────────────────────────── IEM catalogue ────────────────────────────── */

let iemPage = 0;
let iemQuery = "";
let iemRetailers = [];

function iemStatus(text, kind = "") {
  const el = document.getElementById("iem-admin-status");
  if (!el) return;
  el.textContent = text || "";
  el.className = "iem-admin-status" + (kind ? " " + kind : "");
}

function searchIems(event) {
  if (event) event.preventDefault();
  iemQuery = (document.getElementById("iem-query") || {}).value || "";
  iemPage = 0;                       // a new search starts at the beginning
  loadIems();
}

async function loadIems() {
  const list = document.getElementById("iem-admin-list");
  if (!list) return;

  iemStatus("Loading...");

  let data;
  try {
    const url = ADMIN_API.iems + "?page=" + iemPage
      + "&q=" + encodeURIComponent(iemQuery);
    const res = await fetch(url);
    if (!res.ok) { iemStatus("Could not load the catalogue.", "bad"); return; }
    data = await readJson(res);
  } catch (err) {
    iemStatus(err.message || "Could not reach the server.", "bad");
    console.error(err);
    return;
  }

  iemRetailers = data.retailers || [];

  iemStatus(data.total
    ? data.total + " IEM" + (data.total === 1 ? "" : "s")
      + (iemQuery ? ' matching "' + iemQuery + '"' : "")
    : "Nothing matched that search.");

  list.innerHTML = data.iems.map(buildIemRow).join("");
  data.iems.forEach(wireIemRow);
  renderIemPager(data);
}

function buildIemRow(iem) {
  // The measured figures, as text. Editing them by hand would turn an
  // imported measurement into somebody's opinion, which is why there is
  // no input here — see the comment in api/admin/iems.php.
  const measured = iem.measured
    ? `<span class="iem-measured">bass ${iem.bass} dB &middot; presence ${iem.presence} dB &middot; treble ${iem.treble} dB</span>`
    : `<span class="iem-unmeasured">no measurement — excluded from recommendations</span>`;

  const signature = iem.soundSignature
    ? `<span class="iem-signature">${escapeHtml(iem.soundSignature)}</span>` : "";

  const options = ['<option value="">No retailer</option>'].concat(
    iemRetailers.map(r =>
      `<option value="${escapeHtml(r.id)}"${r.id === iem.retailerId ? " selected" : ""}>`
      + `${escapeHtml(r.name)}</option>`)).join("");

  return `
    <div class="iem-row" data-id="${escapeHtml(iem.id)}">
      <div class="iem-row-head">
        ${signature}
        ${measured}
      </div>

      <div class="iem-fields">
        <div>
          <label>Brand</label>
          <input type="text" class="iem-brand" maxlength="120"
            value="${escapeHtml(iem.brand || "")}">
        </div>
        <div>
          <label>Model</label>
          <input type="text" class="iem-name" maxlength="120"
            value="${escapeHtml(iem.name || "")}">
        </div>
        <div>
          <label>Price</label>
          <input type="text" class="iem-price" inputmode="decimal"
            value="${iem.price === null ? "" : escapeHtml(iem.price)}"
            placeholder="blank = unknown">
        </div>
      </div>

      <div class="iem-fields">
        <div style="grid-column: 1 / 3;">
          <label>Shop link</label>
          <input type="text" class="iem-shop" maxlength="500"
            value="${escapeHtml(iem.shopLink || "")}" placeholder="https://...">
        </div>
        <div>
          <label>Retailer</label>
          <select class="iem-retailer">${options}</select>
        </div>
      </div>

      <div class="iem-row-actions">
        <button class="iem-save">Save</button>
        <span class="iem-row-status"></span>
      </div>
    </div>`;
}

function wireIemRow(iem) {
  const el = document.querySelector(`.iem-row[data-id="${CSS.escape(String(iem.id))}"]`);
  if (!el) return;

  const status = el.querySelector(".iem-row-status");
  const say = (text, kind = "") => {
    status.textContent = text;
    status.className = "iem-row-status" + (kind ? " " + kind : "");
  };

  el.querySelector(".iem-save").addEventListener("click", async () => {
    say("Saving...");
    try {
      const res = await sendWithCsrfRetry(token => fetch(ADMIN_API.iems, {
        method: "PUT",
        headers: { "Content-Type": "application/json", "X-CSRF-Token": token },
        body: JSON.stringify({
          id: iem.id,
          brand: el.querySelector(".iem-brand").value,
          name: el.querySelector(".iem-name").value,
          price: el.querySelector(".iem-price").value,
          shopLink: el.querySelector(".iem-shop").value,
          retailerId: el.querySelector(".iem-retailer").value,
        }),
      }));

      const data = await readJson(res);
      say(res.ok ? "Saved." : (data.error || "Could not save."), res.ok ? "ok" : "bad");
    } catch (err) {
      say(err.message || "Could not reach the server.", "bad");
      console.error(err);
    }
  });
}

function renderIemPager(data) {
  const pager = document.getElementById("iem-pager");
  if (!pager) return;

  if (data.pages <= 1) { pager.innerHTML = ""; return; }

  pager.innerHTML =
    `<button id="iem-prev"${data.page === 0 ? " disabled" : ""}>Previous</button>`
    + `<span>Page ${data.page + 1} of ${data.pages}</span>`
    + `<button id="iem-next"${data.page + 1 >= data.pages ? " disabled" : ""}>Next</button>`;

  const prev = document.getElementById("iem-prev");
  const next = document.getElementById("iem-next");
  if (prev) prev.addEventListener("click", () => { iemPage--; loadIems(); });
  if (next) next.addEventListener("click", () => { iemPage++; loadIems(); });
}


/* ─────────────────────── one song at a time ───────────────────────────── */

/**
 * Pause every other player whenever one starts.
 *
 * Each question slot renders its own <audio controls>, and browsers are
 * happy to run all ten at once -- which is useless for the one job this
 * page's player exists to do, namely checking that a slot holds the track
 * you meant to assign. Two songs over each other cannot be checked.
 *
 * Done as a single capture-phase listener on the document rather than a
 * handler bound to each element, for two reasons. "play" does not bubble,
 * so a normal document listener would never see it; capture still does.
 * And the slots are re-rendered whenever a track is saved, so per-element
 * handlers would have to be re-attached every time and the one that got
 * missed would be the bug.
 */
document.addEventListener("play", (event) => {
  const started = event.target;
  if (!(started instanceof HTMLMediaElement)) return;

  document.querySelectorAll("audio, video").forEach((other) => {
    if (other !== started && !other.paused) {
      other.pause();
    }
  });
}, true);


document.addEventListener("DOMContentLoaded", async () => {
  if (!await guardAdminPage()) return;
  loadSlots();
  loadIems();
});
