# R09_viostream_string_iframe: the Viostream iframe goes back to a template string.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~buildIframe(~;
    $to = q~buildIframeX(~;
}
s/\Q$from\E/$to/;
