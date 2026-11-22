# MLI_RAW_UNLESS_OBJECT: any body that does not start like JSON is relayed raw, not only a page.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        return str_starts_with(self::strip_leading($body), '<');~;
    $to = q~        return !in_array(substr(self::strip_leading($body), 0, 1), ['{', '['], true);~;
}
s/\Q$from\E/$to/;
