# PGR_aggregate_skips_not_started: The footer's average leaves out learners who have not started.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~AVG(COALESCE(ac.completionpercentage, 0)) AS avgpercentage~;
    $to0 = q~AVG(ac.completionpercentage) AS avgpercentage~;
}
s/\Q$from0\E/$to0/;
