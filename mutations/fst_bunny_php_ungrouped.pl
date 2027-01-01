# FST_bunny_php_ungrouped: The server's Bunny Stream pattern loses the group around its hosts.
# Literal text on both sides: \Q quotes the pattern and the replacement is a variable.
BEGIN {
    $from = q~\/\/(?:iframe|player)\.mediadelivery~;
    $to = q~\/\/iframe|player\.mediadelivery~;
}
s/\Q$from\E/$to/;
