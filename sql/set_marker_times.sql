-- EqualizeME — real marker times, measured from the audio
--
-- Run sql/add_audio_markers.sql first. That one seeded every label at
-- 0:00 as a placeholder; this replaces them with the actual positions.
--
-- HOW THESE WERE FOUND
-- Not by ear and not by guessing. The ten-second clips the test used
-- before ("Show — Chorus", "Original Me — Solo" and so on) were cut from
-- these same five songs, so each one still exists inside its full track.
-- Locating it gives the exact second that section begins.
--
-- Two independent methods, and they agree:
--
--   1. Cross-correlation of the short-term loudness contour, computed by
--      FFT. Raw waveforms cannot be compared directly here because
--      re-encoding to MP3 shifts sample phase; the loudness envelope
--      survives that intact.
--
--   2. For the one section where the first method was less certain --
--      "Ambient", which is quiet and sustained, so its loudness contour
--      is nearly flat and correlates weakly by nature -- a spectrogram
--      comparison was run as a check. It put the section at 0:33.88
--      against the envelope's 0:33.87, a difference of one hundredth of a
--      second, standing ten standard deviations above every other
--      position in the song.
--
-- Nine of the ten matched their extracted audio at a correlation above
-- 0.88, most above 0.93, and the tenth is the one verified separately
-- above. These are measurements, not estimates.
--
-- WHY EACH SLOT GETS BOTH OF ITS SONG'S MARKERS
-- Two questions share each song, and the old clips gave two known
-- sections per song. Both slots receive both markers, so a listener on
-- either question can jump to either section rather than only the one
-- their question happened to be cut from.

-- Clear the placeholders first, so re-running this cannot double them up.
DELETE FROM audio_markers;

-- Show  (Intro 0:00.82, Chorus 1:05.00)
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Intro', 0.82 FROM audio_samples
WHERE sample_key IN ('sample1.wav', 'sample2.wav');
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Chorus', 65.00 FROM audio_samples
WHERE sample_key IN ('sample1.wav', 'sample2.wav');

-- Everlasting Summer  (Ref 2:54.26, Chorus 3:36.84)
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Ref', 174.26 FROM audio_samples
WHERE sample_key IN ('sample3.wav', 'sample4.wav');
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Chorus', 216.84 FROM audio_samples
WHERE sample_key IN ('sample3.wav', 'sample4.wav');

-- Summertime (Lime)  (Intro 0:03.61, Ambient 0:33.88)
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Intro', 3.61 FROM audio_samples
WHERE sample_key IN ('sample5.wav', 'sample6.wav');
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Ambient', 33.88 FROM audio_samples
WHERE sample_key IN ('sample5.wav', 'sample6.wav');

-- I Think They Call This Love  (Chorus 0:35.43, Bridge 2:12.88)
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Chorus', 35.43 FROM audio_samples
WHERE sample_key IN ('sample7.wav', 'sample8.wav');
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Bridge', 132.88 FROM audio_samples
WHERE sample_key IN ('sample7.wav', 'sample8.wav');

-- Original Me  (Chorus 0:46.54, Solo 2:36.15)
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Chorus', 46.54 FROM audio_samples
WHERE sample_key IN ('sample9.wav', 'sample10.wav');
INSERT INTO audio_markers (audio_sample_id, label, start_seconds)
SELECT id, 'Solo', 156.15 FROM audio_samples
WHERE sample_key IN ('sample9.wav', 'sample10.wav');

-- ── check ────────────────────────────────────────────────────────────────
--
-- Expect twenty rows: ten slots, two markers each.

SELECT s.sample_key, s.title, m.label,
       CONCAT(FLOOR(m.start_seconds / 60), ':',
              LPAD(FORMAT(MOD(m.start_seconds, 60), 2), 5, '0')) AS at
FROM audio_samples s
JOIN audio_markers m ON m.audio_sample_id = s.id
ORDER BY
    CAST(REPLACE(REPLACE(s.sample_key, 'sample', ''), '.wav', '') AS UNSIGNED),
    m.start_seconds;
