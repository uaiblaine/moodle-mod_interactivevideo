# PMA_PROVIDER_CLASS_KEPT: Provider markup keeps class, style, id and data-* attributes.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    || self::page_hook($attribute->nodeName)
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
