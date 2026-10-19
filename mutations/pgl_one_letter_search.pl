# PGL_one_letter_search: A one-letter search scans the user table.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (\core_text::strlen($search) < self::MIN_SEARCH) {~;
    $to0 = q~if (\core_text::strlen($search) < 1) {~;
}
s/\Q$from0\E/$to0/;
