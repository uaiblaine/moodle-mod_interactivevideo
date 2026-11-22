# VW_two_rows_repaired: The locked repair repairs the first of two rows.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~            if (count($records) > 1) {
                if ($report) {~;
    $to = q~            if (false) {
                if ($report) {~;
}
s/\Q$from\E/$to/;
