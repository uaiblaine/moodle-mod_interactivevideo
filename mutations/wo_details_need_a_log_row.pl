# WO_details_need_a_log_row: The locked repair gives up on a learner with no log row in the details pass too.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (!$fromdetails && empty($logrows)) {~;
    $to = q~if (empty($logrows)) {~;
}
s/\Q$from\E/$to/;
