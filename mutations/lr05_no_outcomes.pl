# LR05_no_outcomes: no outcome is rated from a learner's progress.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            outcome_mapping::rate_user('interactivevideo', $instanceid, $userid, $inputs['rows'], $details, $completed);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
