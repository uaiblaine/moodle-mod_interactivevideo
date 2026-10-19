# PHA_whole_rows_above_limit: The report asks for every row of a population above the limit.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (max > 0 && tabledata.page.info().recordsTotal <= max) {~;
    $to0 = q~if (true) {~;
}
s/\Q$from0\E/$to0/;
