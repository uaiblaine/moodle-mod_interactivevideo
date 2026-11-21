# FSN_poster_unquoted: The start screen's url() is unquoted again.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~url('{{posterimage}}')~;
    $to = q~url({{posterimage}})~;
}
s/\Q$from\E/$to/;
