# CDD_text_time_kept: Store a completion time that is not a number.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~unset($detail->timecompleted);~;
    $to = q~// Kept as posted.~;
}
s/\Q$from\E/$to/;
