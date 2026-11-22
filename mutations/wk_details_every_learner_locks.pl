# WK_details_every_learner_locks: Every learner of a details window takes the lock and is re-read, needed or not.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$evidence = self::progress_evidence($records ? reset($records) : null, [], $itemscache[$cmid], false, true);
                    if (!$evidence['missing']) {~;
    $to = q~$evidence = self::progress_evidence($records ? reset($records) : null, [], $itemscache[$cmid], false, true);
                    if (false) {~;
}
s/\Q$from\E/$to/;
