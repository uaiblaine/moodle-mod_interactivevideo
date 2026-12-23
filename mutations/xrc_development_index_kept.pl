# XRC_development_index_kept: The upgrade keeps the single-column index of a development build.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~foreach ([['timecreated', 'id'], ['timecreated']] as $fields) {~;
    $to = q~foreach ([['timecreated', 'id']] as $fields) {~;
}
s/\Q$from\E/$to/;
