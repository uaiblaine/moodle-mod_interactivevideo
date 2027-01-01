# BU_SKIPPED_ROWS_JUDGED: an interaction the editor left out refuses the package for its missing file.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                || in_array($annotation->type, $prevent)
                || !~;
    $to = q~                || !~;
}
s/\Q$from\E/$to/;
