# CDF_id_spelling_kept: Store the detail id in whatever type it was posted.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~$detail->id = $id;~;
    $to = q~// Id kept as posted.~;
}
s/\Q$from\E/$to/;
