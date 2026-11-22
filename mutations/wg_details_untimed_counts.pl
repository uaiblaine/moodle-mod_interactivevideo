# WG_details_untimed_counts: A detail without a completion time (the analytics watch percentage) reads as a completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!isset($detail->timecompleted) || !is_numeric($detail->timecompleted) || (float) $detail->timecompleted <= 0) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
