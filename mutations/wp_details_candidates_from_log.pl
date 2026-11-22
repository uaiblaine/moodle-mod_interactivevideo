# WP_details_candidates_from_log: The details pass takes its candidates from the log, as the repair pass does.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~foreach ($fromdetails ? array_keys($recorded) : $loggedids as $logid) {~;
    $to = q~foreach ($loggedids as $logid) {~;
}
s/\Q$from\E/$to/;
