# RS_EMPTY_HASH_BINDS: the empty file's hash names an item.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($hash !== '' && $hash !== sha1('')) {~;
    $to = q~if ($hash !== '') {~;
}
s/\Q$from\E/$to/;
