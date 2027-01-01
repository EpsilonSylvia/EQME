-- Auto-play on by default.
--
-- Two separate things, and the distinction matters:
--
--   1. The column default, which only affects rows created from now on.
--   2. The rows that already exist.
--
-- Only the first runs automatically. Existing rows are left alone because
-- a 0 in there may be a deliberate choice somebody made in Settings, and
-- silently flipping a stored preference is worse than an inconsistent
-- default. The UPDATE for those is at the bottom, commented out, so it is
-- a decision rather than a side effect.
--
-- api/settings.php also returns autoPlay = true for a user who has no
-- settings row at all, which is the case this migration cannot reach.

ALTER TABLE settings
    ALTER COLUMN auto_play SET DEFAULT 1;


-- Optional, and only if you decide the stored zeros are leftovers from the
-- old default rather than real choices. Uncomment deliberately.
--
-- UPDATE settings SET auto_play = 1 WHERE auto_play = 0;
