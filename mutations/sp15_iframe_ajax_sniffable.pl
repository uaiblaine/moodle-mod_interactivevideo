# SP15_iframe_ajax_sniffable: the iframe editor's script lets the browser sniff its answers.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~header('X-Content-Type-Options: nosniff');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
