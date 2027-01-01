-- ─────────────────────────────────────────────────────────────────────────
-- Keep the pre-assessment answers with the result they produced.
--
-- WHY THIS EXISTS
--
-- The six written questions are scored into a starting estimate by
-- quiz_score_answers() and then discarded. The listening test runs, the
-- result is saved, and the answers that shaped it are gone.
--
-- That throws away the one dataset this system is in a position to build.
-- Each completed test is a labelled example -- six answers in, three
-- measured preferences out -- and it is exactly what a model would need to
-- predict the starting estimate instead of using hand-written weights.
-- Gathering it from now on costs nothing. Gathering it for tests already
-- taken is impossible, which is the whole reason this is urgent: the
-- evaluation round is the largest batch of assessments this project will
-- ever collect, and it does not come round twice.
--
-- TWO COLUMNS, NOT ONE
--
-- quiz_answers is what the listener chose. quiz_seed is the starting
-- estimate those answers produced *at the time the test was taken*.
--
-- The second looks redundant -- the seed is a pure function of the answers
-- -- and it is, right up until someone edits the weights in pre_quiz.php.
-- After that, recomputing the seed for an old row silently gives a number
-- that row never used, and the hand-weighted baseline a model gets compared
-- against would be contaminated without anything looking wrong. Storing it
-- makes a mid-collection weight change visible instead of invisible.
--
-- Both are nullable. Rows written before this migration have no answers to
-- record, and a null that means "not captured" is honest where a zero or an
-- empty object would be a fabrication.
-- ─────────────────────────────────────────────────────────────────────────


-- ── 1. look first ────────────────────────────────────────────────────────
--
-- Run this on its own before the ALTER. If quiz_answers is already listed,
-- the migration has been applied and running it again will error.

SHOW COLUMNS FROM auditory_profiles;


-- ── 2. add the columns ───────────────────────────────────────────────────
--
-- JSON here is the same choice the iems table already makes for
-- iem_fr_curve. On MariaDB -- which is what both XAMPP and the live host
-- actually run -- JSON is an alias for LONGTEXT with a validity check, so
-- this behaves identically in development and in production.

ALTER TABLE auditory_profiles
    ADD COLUMN quiz_answers JSON NULL
        COMMENT 'The six pre-assessment answers, as submitted'
        AFTER apparatus,
    ADD COLUMN quiz_seed JSON NULL
        COMMENT 'Starting estimate these answers produced, as of that test'
        AFTER quiz_answers;


-- ── 3. check ─────────────────────────────────────────────────────────────

SHOW COLUMNS FROM auditory_profiles;


-- ── 4. after a test has been taken ───────────────────────────────────────
--
-- Take one test on the live site, then run this. It should show one row
-- with both columns populated. If they are null, the deploy is incomplete:
-- api/quiz_record.php and the updated api/test-start.php and
-- api/test-answer.php all have to be uploaded together.
--
-- Deliberately no user_id, no email and no gain values -- this is a
-- deployment check, and it should not need to be a privacy decision.

-- SELECT id, quiz_answers, quiz_seed
-- FROM auditory_profiles
-- ORDER BY id DESC
-- LIMIT 1;


-- ── 5. how many examples are trainable ───────────────────────────────────
--
-- The honest denominator for anything the paper claims about the model.
-- Rows from before the migration are not training data, and counting them
-- would overstate n.

-- SELECT COUNT(*) AS trainable
-- FROM auditory_profiles
-- WHERE quiz_answers IS NOT NULL;
