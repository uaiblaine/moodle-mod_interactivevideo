# OXC_OEMBED_ANY_SCHEME: Let src, href and data name any scheme but javascript: and vbscript:.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~|| self::foreign_scheme($attribute->nodeName, $attribute->nodeValue)~;
    $to = q~|| false~;
}
s/\Q$from\E/$to/;
