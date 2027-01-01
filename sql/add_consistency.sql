-- ─────────────────────────────────────────────────────────────────────────
-- Record whether the listener reproduced their own opening judgement.
--
-- WHY THIS EXISTS
--
-- The test now replays its first comparison as an eleventh question, and
-- api/consistency.php uses the answer to scale the confidence score. That
-- scaling is visible in confidence_score, but the fact behind it is not:
-- a 44 could be a careful listener on a short test or an inattentive one
-- on a full test, and those are different things.
--
-- Storing the flag separately keeps them apart, and gives the evaluation
-- a number it can otherwise never have -- what proportion of respondents
-- reproduced a judgement they had made ten questions earlier. That is a
-- statement about the instrument rather than about any one person, and it
-- is the kind of thing a panel asks for when it asks how you know the
-- test measures anything.
--
-- Like the quiz answers, this can only be gathered going forward.
--
-- NULLABLE, AND THE NULL MEANS SOMETHING
--
-- Three values, not two. TRUE and FALSE are answers to the replay; NULL
-- means no replay was asked -- a test taken before this existed, or one
-- whose session lost the opening pair. Defaulting those to FALSE would
-- quietly count them as failures and understate the result.
-- ─────────────────────────────────────────────────────────────────────────


-- ── 1. look first ────────────────────────────────────────────────────────

SHOW COLUMNS FROM auditory_profiles;


-- ── 2. add the column ────────────────────────────────────────────────────

ALTER TABLE auditory_profiles
    ADD COLUMN consistent TINYINT(1) NULL
        COMMENT 'Replay of the opening comparison: 1 agreed, 0 did not, NULL not asked'
        AFTER confidence_score;


-- ── 3. check ─────────────────────────────────────────────────────────────

SHOW COLUMNS FROM auditory_profiles;


-- ── 4. after a test has been taken ───────────────────────────────────────
--
-- Take one test and answer the eleventh question the same way you
-- answered the first. This should come back 1, with the confidence
-- unreduced. Answer it the other way and it should be 0, with the
-- confidence multiplied by 0.55.

-- SELECT id, confidence_score, consistent
-- FROM auditory_profiles
-- ORDER BY id DESC
-- LIMIT 1;


-- ── 5. the figure for the evaluation chapter ─────────────────────────────
--
-- Tests from before the migration are excluded by the WHERE, because they
-- were never asked and counting them either way would be wrong.

-- SELECT COUNT(*)                        AS tests_with_a_replay,
--        SUM(consistent)                 AS reproduced,
--        ROUND(100 * AVG(consistent), 1) AS percent_reproduced
-- FROM auditory_profiles
-- WHERE consistent IS NOT NULL;
