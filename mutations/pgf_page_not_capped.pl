# PGF_page_not_capped: A page is as long as asked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from0 = q~$length = max(1, min($length, self::MAX_LENGTH));~;
    $to0 = q~$length = max(1, $length);~;
}
s/\Q$from0\E/$to0/;
