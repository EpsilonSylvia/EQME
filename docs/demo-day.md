# Demo day checklist

The live site is on free hosting with no uptime guarantee and has gone down
twice in one day. Assume it will be down when you need it, and make that
not matter.

---

## Part 1 — Make localhost demo-ready

Do this at least a day before, not on the morning.

### 1. Start the services

Open **XAMPP Control Panel** and press **Start** on:

- **Apache**
- **MySQL**

Both should turn green. If Apache refuses, something else is using port 80
— usually Skype or IIS. XAMPP's log says which.

### 2. Check the site loads

    http://localhost/equalizeme-ai/index.html

If you get a directory listing or a 404, the project folder is not where
Apache expects. It must be inside `C:\xampp\htdocs`.

### 3. Make the local database match the live one

This is the step people forget. Your local database is months behind the
live one unless you have been keeping it current.

In **phpMyAdmin on the live site** (InfinityFree):

1. Select the `if0_..._equalizeme` database
2. **Export** tab → Quick → SQL → **Go**
3. You get a `.sql` file

In **local phpMyAdmin** (`http://localhost/phpmyadmin`):

1. Create a database called `equalizeme` if it does not exist
2. Select it → **Import** tab → choose the file you just exported → **Go**

Now both have the same users, the same IEM catalogue, the same songs and
the same markers.

### 4. Check api/config.local.php

It must exist in `api/` and point at your LOCAL database, not the live one.
The local file should read roughly:

    'database' => [
        'host'     => '127.0.0.1',
        'name'     => 'equalizeme',
        'user'     => 'root',
        'password' => '',
    ],
    'environment' => 'development',
    'base_url'    => '',
    'require_email_verification' => false,

`require_email_verification` matters: with it on and SMTP off, a new
account cannot log in because the confirmation email goes to a log file
instead of an inbox. Leave it false locally.

### 5. Run the whole thing once, start to finish

Log in, take a complete listening test, look at the recommendations, open
the admin page. If anything is broken you want to find out now.

### 6. Know the two things that WILL differ locally

- **Song search and genre previews need the internet.** They call Audius.
  No connection, no previews — the listening test itself still works
  because those files are on disk.
- **Emails go to `logs/sent-mail.log`**, not to an inbox. Do not try to
  demonstrate password reset or signup verification from localhost.

---

## Part 2 — On the day

### Bring

- [ ] The laptop with XAMPP working, **tested that morning**
- [ ] Wired earphones or IEMs — two pairs if the panel wants to listen
- [ ] A charger
- [ ] The backup video (below), on the laptop itself, not in the cloud
- [ ] An account you know the password to, with **more than one completed
      test** so the profile history and the weighted average have something
      to show

### Record a backup video beforehand

Ten minutes of work, and it covers the case where both the host and the
laptop fail. Screen-record one full run: sign in, the six questions with a
genre preview playing, the listening test with A/B switching and a marker
click, the results with the interpretation text, the recommendations, the
admin page. Narrate it or caption it.

### Decide who drives

One person on the laptop, one talking. Switching mid-demo wastes time and
looks unrehearsed.

---

## Part 3 — If it breaks in front of the panel

**Site shows 502 or will not load** — say "our host is free tier and it is
having an outage, I will run it locally," and switch. Do not spend two
minutes refreshing.

**Audio will not play** — the browser blocks audio until the page is
clicked. Click anywhere on the page, then press play again.

**A and B sound identical** — check the earphones are actually plugged in
and the system volume is up. Bass and treble differences are inaudible on
laptop speakers; this is expected, not a fault, and it is worth saying so
out loud rather than looking puzzled.

**A page shows an old version** — add `?x=1` to the address. It is a cache,
not a bug.

**Something errors and you cannot fix it** — move on to the next part of
the demo and offer to show that piece in the video. Do not debug live.
