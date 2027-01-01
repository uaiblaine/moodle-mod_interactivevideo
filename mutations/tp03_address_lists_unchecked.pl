# TP03_address_lists_unchecked: A srcset or ping list is kept whatever addresses it holds.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~        if (!in_array($name, self::ADDRESS_LIST_ATTRIBUTES, true)) {
            return false;
        }
~;
    $to = q~        return false;
~;
}
s/\Q$from\E/$to/;
