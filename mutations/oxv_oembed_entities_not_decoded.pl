# OXV_OEMBED_ENTITIES_NOT_DECODED: Read an address attribute as the serialiser left it, without decoding HTML 5 references.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~self::bare_value(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5)),~;
    $to = q~self::bare_value($value),~;
}
s/\Q$from\E/$to/;
