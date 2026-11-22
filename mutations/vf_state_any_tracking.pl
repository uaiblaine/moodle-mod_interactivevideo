# VF_state_any_tracking: The state probe takes an activity with manual completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~AND cm.completion = :automatic~;
    $to = q~AND (cm.completion = :automatic OR cm.completion > 0)~;
}
s/\Q$from\E/$to/;
