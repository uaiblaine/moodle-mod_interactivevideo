# PGK_search_ignored: The global search is never applied.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~if (\core_text::strlen($search) < self::MIN_SEARCH) {~;
    $to0 = q~if (true) {~;
}
s/\Q$from0\E/$to0/;
