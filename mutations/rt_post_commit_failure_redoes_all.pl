# RT_post_commit_failure_redoes_all: A repair whose post-commit work failed is queued as owing the whole repair.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::note_failure($summary, $sweep->report, $cmid, $userid, $e, true);~;
    $to = q~self::note_failure($summary, $sweep->report, $cmid, $userid, $e, false);~;
}
s/\Q$from\E/$to/;
