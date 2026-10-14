# TC_cell_class_missing: The report column no longer marks its cells.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~data-cell iv-report-cell",~;
    $to = q~data-cell",~;
}
s/\Q$from\E/$to/;
