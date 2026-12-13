# bp13_poster_sniffable: Let the browser sniff the generated image's type.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~header('X-Content-Type-Options: nosniff');~;
    $to = q~~;
}
s/\Q$from\E/$to/;
