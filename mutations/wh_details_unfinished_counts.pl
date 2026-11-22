# WH_details_unfinished_counts: A detail that says completed false reads as a completion.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (property_exists($detail, 'completed') && empty($detail->completed)) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
