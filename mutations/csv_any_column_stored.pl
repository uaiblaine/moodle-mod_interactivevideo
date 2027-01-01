# CSV_ANY_COLUMN_STORED: any column of a dropped list reaches the activity record.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (in_array($header, $columns, true)) {~;
    $to = q~if (true) {~;
}
s/\Q$from\E/$to/;
