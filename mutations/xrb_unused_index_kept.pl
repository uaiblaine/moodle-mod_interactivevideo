# XRB_unused_index_kept: The upgrade keeps the index only the removed search walked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~foreach ([['timecreated', 'id'], ['timecreated']] as $fields) {~;
    $to = q~foreach ([['timecreated']] as $fields) {~;
}
s/\Q$from\E/$to/;
