# RJ_detail_xp_first: Compare xp before timecompleted and percentage.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~foreach (['timecompleted', 'percentage', 'xp'] as $field) {~;
    $to = q~foreach (['xp', 'percentage', 'timecompleted'] as $field) {~;
}
s/\Q$from\E/$to/;
