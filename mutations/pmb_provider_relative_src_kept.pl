# PMB_PROVIDER_RELATIVE_SRC_KEPT: A relative src or data address in provider markup stays.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~                    || self::relative_address($attribute->nodeName, $attribute->nodeValue)
~;
    $to = q~~;
}
s/\Q$from\E/$to/;
