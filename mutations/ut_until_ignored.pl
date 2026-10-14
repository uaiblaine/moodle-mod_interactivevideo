# UT_until_ignored: The incremental walk goes past the end of its period.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    AND $timecolumn <= :until $filter~;
    $to = q~                    $filter~;
}
s/\Q$from\E/$to/;
