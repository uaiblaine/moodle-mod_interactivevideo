# SGM_graded_xp_unclamped: record_graded_completion stores the grader's XP above the interaction's worth.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        $completion = self::clamp_completion_detail($completion, (float) $completioninputs['items'][$toggledid]);
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
