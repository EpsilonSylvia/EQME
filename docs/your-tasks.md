# Step by step — what is left for you

Do them in this order. Task 2 depends on task 1, and task 5 depends on
task 4.

---

## Task 1 — Set the marker times

**Why:** the markers exist but they are all sitting at 0:00, which is a
placeholder. Right now every flag on the waveform points at the start of
the song.

**You need:** earphones, about 20 minutes.

1. Open `equalizeme.freehosting.dev/admin.html`
   (or `http://localhost/equalizeme-ai/admin.html` if the host is down)

2. You will see ten slots, labelled Question 1 to Question 10.

3. Notice the pairing — these share a song, so you only listen five times:

   | Song | Slots |
   |---|---|
   | Show | 1 and 2 |
   | Everlasting Summer | 3 and 4 |
   | Summertime (Lime) | 5 and 6 |
   | I Think They Call This Love | 7 and 8 |
   | Original Me | 9 and 10 |

4. On **Question 1**, press play on the small audio player in that slot.

5. Listen. Watch the player's time counter. Write down where the parts
   start — you are looking for the chorus above all, because that is where
   EQ differences are easiest to judge.

6. In the **Markers** box for that slot, type them like this:

       Intro 0:00, Chorus 1:12

   - label, then a space, then the time
   - separate each one with a comma
   - two or three per song is plenty, you do not need every section

7. Press **Save**. It should say "Saved."

   If you mistyped, it refuses and tells you which entry it could not read.
   That is deliberate — it will not save a marker wrong and let you find
   out later.

8. Copy that same line into **Question 2** and Save. Same song, so the
   times are the same.

9. Repeat for slots 3, 5, 7, 9 — then paste each into 4, 6, 8, 10.

**Done when:** all ten slots have real times, and none of them say only
`0:00`.

---

## Task 2 — One full test with earphones

**Why:** nothing has ever been checked on hardware that can reproduce
bass. Your laptop speakers cannot, so two of the three frequency bands
have never actually been heard by anyone.

**You need:** wired earphones. Not speakers. Not Bluetooth if you can
avoid it.

1. Plug in earphones. Play any song first to confirm sound is coming out
   of them and not the laptop.

2. Open `equalizeme.freehosting.dev/test.html`

3. Press **Get Started**.

4. Answer the six questions. While you are there, check the previews:
   - clicking a genre should play a track in that genre
   - clicking an ideal-sound option should play that same track with the
     tuning changed, without restarting

5. Press **Continue to Listening Test**.

6. For each of the ten questions:
   - press **Play**
   - click **A**, then **B**, then **A** again while the music keeps going
   - pick whichever sounds better

7. As you go, check these four things:
   - [ ] Can you hear a difference between A and B?
   - [ ] Do your marker flags appear along the top of the waveform?
   - [ ] Does clicking a flag jump the playhead to that part of the song?
   - [ ] Does clicking the waveform itself seek normally?

8. Finish all ten and reach the results screen.

9. On the results screen, check the **Hear it on any song** panel appears
   with popular Audius tracks already listed, and that switching between
   **Your profile** and **Flat** changes the sound.

**Tell me if:** A and B sound identical through earphones. On speakers
that is expected; on earphones it would mean a real bug.

---

## Task 3 — The admin security check

**Why:** the admin page is hidden from ordinary users, but hiding a link
is not security. This proves the server actually refuses them.

**You need:** a second account that is NOT an admin. Register one if you
have none — any email will do while `require_email_verification` is off.

1. Open an **incognito window** (Ctrl+Shift+N). This matters: it keeps
   your admin session separate.

2. Log in as the second account.

3. Type this address directly:

       equalizeme.freehosting.dev/admin.html

   **Expected:** you get bounced to the homepage. You should not see the
   song slots.

4. Still in that window, press F12 → Console, and paste:

       (await fetch("api/admin/songs.php")).status

5. **Expected: `404`.**

   - `404` — correct, the server refuses and does not even admit the page
     exists
   - `403` — wrong, tell me
   - `200` — the guard is broken, tell me immediately

**Done when:** you have seen 404 with your own eyes.

---

## Task 4 — Write the page copy

**Why:** I can build the pages in an hour, but the words have to be yours.

Open a document and write:

**Project Description** — four or five paragraphs:
- what EqualizeME is, in plain language
- the problem it solves
- how the listening test works, without jargon
- what the recommendations are based on
- what it is not (not a hearing test, not medical)

**Group Members** — for each of the four of you:
- full name
- role on the project
- a photo if you want one on the page

Send it to me and I will build both pages.

---

## Task 5 — Record the backup video

**Why:** if the host is down AND the laptop misbehaves, this is what you
show. Ten minutes of work.

1. Press **Win + G** to open Xbox Game Bar, or use any screen recorder.

2. Record one complete run, unhurried:
   - sign in
   - the six questions, with a genre preview playing
   - the listening test, showing A/B switching and clicking a marker
   - the results, including the written interpretation under a
     recommendation
   - the recommendations page
   - the admin page

3. Save it **on the laptop itself**, not only in the cloud.

---

## Task 6 — Make an account with a history

**Why:** the profile history and the weighted average are a real feature
and they look empty with only one test. A panel asking "what does taking
it twice do?" needs something to see.

Take the listening test at least twice on the same account — three is
better. Then open `profile-history.html` and confirm it shows more than
one entry.

---

## Task 7 — Push your commits

In PowerShell, from `C:\xampp\htdocs\equalizeme-ai`:

    git add -A
    git status

Check `api/config.local.php` is NOT in the list. Then:

    git commit -m "Audius trending, uploads fix, profile picture fallback, demo day checklist"
    git push

---

## Task 8 — Prepare the localhost fallback

See `docs/demo-day.md`. The short version: start Apache and MySQL, export
the live database and import it locally, check `api/config.local.php`
points at the local database, and run one full test to prove it works.

Do this a day early, not on the morning.
