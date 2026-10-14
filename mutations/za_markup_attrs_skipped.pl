# ZA_markup_attrs_skipped: Leave title and popover content unsanitised.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if (value !== null && value.includes('<')) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
