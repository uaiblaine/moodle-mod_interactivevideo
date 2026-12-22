# VS65_disabled_callback_asked: the callback the site turned off is asked.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~if ($definition['disabled']) {~;
    $to = q~if (false) {~;
}
s/\Q$from\E/$to/;
