# VWB_end_at_start_allowed: A viewer's end may sit at or below the stored start.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|| (float) $end <= (float) $current->starttime~;
    $to = q~~;
}
s/\Q$from\E/$to/;
