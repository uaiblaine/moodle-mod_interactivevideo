# WN_details_walk_bounded_by_since: The details pass walks from the run's since, as an incremental walk.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$detailsweep->incremental = false;~;
    $to = q~$detailsweep->incremental = $sweep->incremental;~;
}
s/\Q$from\E/$to/;
